<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

/**
 * The request to save a new revision (`POST /contents/{id}/revisions`).
 */
final readonly class NewRevision
{
    /**
     * @param array<array-key, mixed> $fields decoded `fields` object
     * @param array<array-key, mixed> $document decoded `charta.content` document
     */
    public function __construct(
        public string $title,
        public array $fields,
        public array $document,
    ) {}
}
