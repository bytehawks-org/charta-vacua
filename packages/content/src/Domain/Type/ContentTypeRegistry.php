<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Domain\Type;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;

/**
 * The content types known to the installation, by ID.
 *
 * An ID is registered once. Content of a type that is not here is kept and
 * reported as unknown by the callers (ADR-024 section 2); this class only answers
 * "is it known".
 */
final class ContentTypeRegistry
{
    /** @var array<string, ContentTypeDefinition> */
    private array $types = [];

    /**
     * @throws ContentException with {@see ContentErrorCode::TypeDuplicate}
     */
    public function register(ContentTypeDefinition $type): void
    {
        if (isset($this->types[$type->id])) {
            throw new ContentException(ContentErrorCode::TypeDuplicate, 'A content type ID is defined twice.', ['type' => $type->id]);
        }
        $this->types[$type->id] = $type;
    }

    public function get(string $id): ?ContentTypeDefinition
    {
        return $this->types[$id] ?? null;
    }

    /**
     * @return list<ContentTypeDefinition> sorted by ID
     */
    public function all(): array
    {
        $types = $this->types;
        ksort($types, SORT_STRING);

        return array_values($types);
    }
}
