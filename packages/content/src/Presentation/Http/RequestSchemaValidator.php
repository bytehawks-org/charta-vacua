<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Presentation\Http;

use ChartaVacua\Content\Application\ContentViolation;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Validator;

/**
 * Validates a request body against a schema of the OpenAPI document that the
 * module fragments assemble (ADR-010 and ADR-024 section 6), so the published
 * contract and the runtime check cannot diverge. The class gets the text of the
 * document from a provider and never reads a file: the API needs nothing under `docs/`.
 *
 * The provider is called once, on the first validation, and its result is kept
 * for the life of the instance. A failing provider, a document that is not valid
 * JSON, or an unknown schema name is a server fault (`\Throwable`, so a 500):
 * the check never passes silently. This class checks the shape only. The meaning of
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
     * @param \Closure(): string $document returns the text of the OpenAPI document; called at most once
     */
    public function __construct(private readonly \Closure $document) {}

    /**
     * @param string $schema component name, for example `ContentCreateRequest`
     * @param mixed $body the body decoded with objects (`json_decode($json, false)`), so `{}` and `[]` differ
     *
     * @return list<ContentViolation> empty when the body is valid
     *
     * @throws \Throwable when the document cannot be built or has no such schema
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
            $text = ($this->document)();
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
