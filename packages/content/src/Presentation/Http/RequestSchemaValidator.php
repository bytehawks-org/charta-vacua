<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Presentation\Http;

use ChartaVacua\Content\Application\ContentViolation;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Validator;

/**
 * Validates a request body against a schema of the generated OpenAPI document
 * (`docs/api/openapi.json`, ADR-010 and ADR-024 section 6), so the published
 * contract and the runtime check cannot diverge.
 *
 * The document is read once, on the first call. A missing or unreadable file, or
 * an unknown schema name, is a server fault (`\RuntimeException`, so a 500): the
 * check never passes silently. This class checks the shape only. The meaning of
 * the values (known type, allowed locale, blocks) belongs to the use cases.
 *
 * Violations carry the RFC 6901 pointer of the failing member and a stable
 * `input.*` code, never the submitted value.
 */
final class RequestSchemaValidator
{
    private const string BASE = 'urn:charta-vacua:content:document';

    /** At most this many leaf errors are reported. */
    private const int MAX_ERRORS = 50;

    private ?Validator $validator = null;

    /**
     * @param string $documentFile absolute path of the committed OpenAPI document
     */
    public function __construct(private readonly string $documentFile) {}

    /**
     * @param string $schema component name, for example `ContentCreateRequest`
     * @param mixed $body the body decoded with objects (`json_decode($json, false)`), so `{}` and `[]` differ
     *
     * @return list<ContentViolation> empty when the body is valid
     *
     * @throws \RuntimeException when the document cannot be read or has no such schema
     */
    public function violations(mixed $body, string $schema): array
    {
        $result = $this->validator()->validate($body, self::BASE . '#/components/schemas/' . $schema);
        $error = $result->error();
        if ($error === null) {
            return [];
        }
        $found = [];
        $this->collect($error, $found);

        return array_values($found);
    }

    private function validator(): Validator
    {
        if ($this->validator === null) {
            $text = @file_get_contents($this->documentFile);
            if ($text === false) {
                throw new \RuntimeException('The OpenAPI document cannot be read.');
            }
            $validator = new Validator(null, self::MAX_ERRORS, false);
            $resolver = $validator->resolver();
            if ($resolver === null) {
                throw new \RuntimeException('The schema validator has no resolver.');
            }
            $resolver->registerRaw($text, self::BASE);
            $this->validator = $validator;
        }

        return $this->validator;
    }

    /**
     * Walks to the leaf errors. A wrapper (`properties`, `$ref`) only groups its children.
     *
     * @param array<string, ContentViolation> $found keyed by pointer and code, so a repeat is dropped
     */
    private function collect(ValidationError $error, array &$found): void
    {
        $children = $error->subErrors();
        if ($children !== []) {
            foreach ($children as $child) {
                if ($child instanceof ValidationError) {
                    $this->collect($child, $found);
                }
            }

            return;
        }
        $base = '';
        foreach ($error->data()->fullPath() as $step) {
            $base .= '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $step);
        }
        $args = $error->args();
        $keyword = $error->keyword();
        $names = match ($keyword) {
            'required' => $args['missing'] ?? [],
            'additionalProperties' => $args['properties'] ?? [],
            default => [null],
        };
        $code = match ($keyword) {
            'required' => ContentViolation::INPUT_REQUIRED,
            'additionalProperties' => ContentViolation::INPUT_UNKNOWN_KEY,
            'type' => ContentViolation::INPUT_TYPE,
            'minLength', 'minItems', 'minProperties' => ContentViolation::INPUT_EMPTY,
            'maxLength', 'maxItems', 'maxProperties' => ContentViolation::INPUT_TOO_LONG,
            default => ContentViolation::INPUT_FORMAT,
        };
        if (!is_array($names)) {
            $names = [null];
        }
        foreach ($names as $name) {
            $pointer = $base . (is_string($name) ? '/' . str_replace(['~', '/'], ['~0', '~1'], $name) : '');
            $found[$pointer . "\0" . $code] ??= new ContentViolation($code, $pointer);
        }
    }
}
