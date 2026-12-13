<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Document;

/**
 * Definition of a mark type (ADR-006).
 *
 * The JSON Schema checks the structure of the mark attributes. The optional
 * semantic check covers rules a schema cannot express, such as the URL scheme
 * allowlist.
 */
final readonly class MarkType
{
    /**
     * @param \stdClass $schema decoded JSON Schema (draft 2020-12) of the attrs object
     * @param (\Closure(array<array-key, mixed>): ?DocumentViolationCode)|null $semanticCheck
     *        receives the attrs that passed the schema; returns a violation code or null
     */
    public function __construct(
        public string $id,
        public \stdClass $schema,
        public ?\Closure $semanticCheck = null,
    ) {}
}
