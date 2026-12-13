<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Domain\Type;

/**
 * A content type: a declarative definition loaded from a JSON file
 * (ADR-024 section 3). Immutable.
 */
final readonly class ContentTypeDefinition
{
    /**
     * @param string $id `<prefix>/<name>`, for example `core/article`
     * @param string $owner ID of the module that ships the definition
     * @param string $label message key of the owner
     * @param array<string, FieldDefinition> $fields by field name
     * @param list<string> $blocks block types allowed at the top level of the document
     */
    public function __construct(
        public string $id,
        public string $owner,
        public int $version,
        public string $label,
        public array $fields,
        public array $blocks,
    ) {}

    public function field(string $name): ?FieldDefinition
    {
        return $this->fields[$name] ?? null;
    }
}
