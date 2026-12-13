<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Database\Uuid;

/**
 * The request to create a content item (ADR-024 section 6, `POST /contents`).
 * The fields are already checked for shape by {@see ContentRequestParser}; the
 * use case checks the meaning.
 */
final readonly class NewContent
{
    /**
     * @param string|null $slug explicit slug; null derives it from the title
     * @param array<array-key, mixed> $fields decoded `fields` object
     * @param array<array-key, mixed> $document decoded `charta.content` document
     * @param Uuid|null $translationGroupId an existing group to join; null starts a new group
     */
    public function __construct(
        public string $type,
        public string $locale,
        public ?string $slug,
        public string $title,
        public array $fields,
        public array $document,
        public ?Uuid $translationGroupId,
    ) {}
}
