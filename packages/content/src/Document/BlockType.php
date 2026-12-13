<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Document;

/**
 * Definition of a block type at one schema version (ADR-006).
 *
 * `allowedChildren` is null when the type has no `children` member. A list
 * (possibly of one type) means `children` is required and each child must have
 * one of the listed types.
 */
final readonly class BlockType
{
    /**
     * @param int $version version `v` of the attrs schema, at least 1
     * @param \stdClass $schema decoded JSON Schema (draft 2020-12) of the attrs object
     * @param bool $hasText the block carries a `text` list of spans
     * @param list<string>|null $allowedChildren allowed child block types, or null for no children
     * @param bool $allowsMarks spans of this block may carry marks
     */
    public function __construct(
        public string $id,
        public int $version,
        public \stdClass $schema,
        public bool $hasText,
        public ?array $allowedChildren,
        public bool $allowsMarks = true,
    ) {}
}
