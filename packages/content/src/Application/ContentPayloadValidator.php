<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Content\Document\DocumentHasher;
use ChartaVacua\Content\Document\DocumentNormalizer;
use ChartaVacua\Content\Document\DocumentValidator;
use ChartaVacua\Content\Document\TypeRegistry;
use ChartaVacua\Content\Domain\Type\ContentTypeDefinition;
use ChartaVacua\Content\Domain\Type\FieldValidator;

/**
 * Validates the `fields` and the `document` of a request against a content
 * type, then normalizes the document and hashes it (ADR-024 sections 3 and 5,
 * ADR-006).
 *
 * Checks, in one pass so a client sees all errors: the fields against the
 * type (JSON Schema per field); the document against the block catalogue;
 * the top-level blocks against the `document.blocks` list of the type (a block
 * of a type unknown to the catalogue is preserved, as ADR-006 requires); and
 * NUL characters, which the `jsonb` column cannot store. The collection stops
 * at {@see self::MAX_VIOLATIONS}.
 *
 * It does no I/O.
 */
final class ContentPayloadValidator
{
    public const int MAX_VIOLATIONS = 100;

    public function __construct(
        private readonly DocumentValidator $documents,
        private readonly DocumentNormalizer $normalizer,
        private readonly TypeRegistry $registry,
    ) {}

    /**
     * @param array<array-key, mixed> $fields
     * @param array<array-key, mixed> $document
     *
     * @throws ValidationFailedException with code and pointer of every failure
     */
    public function validate(ContentTypeDefinition $type, array $fields, array $document): ValidatedPayload
    {
        $violations = [];
        foreach ((new FieldValidator($type))->validate($fields) as $violation) {
            $violations[] = new ContentViolation($violation->code->value, '/fields' . $violation->pointer);
        }
        foreach ($fields as $name => $value) {
            if (is_string($value) && str_contains($value, "\0")) {
                $violations[] = new ContentViolation(ContentViolation::INPUT_FORMAT, '/fields/' . self::escape((string) $name));
            }
        }

        $result = $this->documents->validate($document);
        foreach ($result->violations as $violation) {
            $violations[] = new ContentViolation($violation->code->value, '/document' . $violation->pointer);
        }
        $this->checkAllowedBlocks($type, $document, $violations);
        $this->findNul($document, '/document', $violations);

        if ($violations !== []) {
            throw new ValidationFailedException(array_slice($violations, 0, self::MAX_VIOLATIONS));
        }

        $normalized = $this->normalizer->normalize($document);

        return new ValidatedPayload($fields, $normalized, DocumentHasher::hash($normalized));
    }

    /**
     * @param array<array-key, mixed> $document
     * @param list<ContentViolation> $violations
     */
    private function checkAllowedBlocks(ContentTypeDefinition $type, array $document, array &$violations): void
    {
        $blocks = $document['blocks'] ?? [];
        if (!is_array($blocks)) {
            return;
        }
        foreach ($blocks as $index => $block) {
            if (!is_array($block) || !is_string($block['type'] ?? null)) {
                continue;
            }
            // The catalogue is the validator's; a type outside it is preserved verbatim.
            if (!in_array($block['type'], $type->blocks, true) && $this->registry->block($block['type']) !== null) {
                $violations[] = new ContentViolation(ContentViolation::BLOCK_NOT_ALLOWED, '/document/blocks/' . $index . '/type');
            }
        }
    }

    /**
     * @param list<ContentViolation> $violations
     */
    private function findNul(mixed $value, string $pointer, array &$violations): void
    {
        if (count($violations) >= self::MAX_VIOLATIONS) {
            return;
        }
        if (is_string($value)) {
            if (str_contains($value, "\0")) {
                $violations[] = new ContentViolation(ContentViolation::INPUT_FORMAT, $pointer);
            }

            return;
        }
        if (is_array($value)) {
            foreach ($value as $key => $child) {
                $this->findNul($child, $pointer . '/' . self::escape((string) $key), $violations);
            }
        }
    }

    private static function escape(string $key): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $key);
    }
}
