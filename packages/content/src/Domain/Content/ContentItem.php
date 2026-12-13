<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Domain\Content;

use ChartaVacua\Content\Domain\Locale\ContentLocale;
use ChartaVacua\Content\Domain\Slug\Slug;
use ChartaVacua\Database\Uuid;

/**
 * A content item: the stable identity of one piece of content in one locale
 * (ADR-024 section 2). Its text lives in revisions; the item only points to the
 * current one. Immutable: a change produces a new instance.
 *
 * `lockVersion` is the optimistic concurrency token. It grows by one on each
 * change and is the value of the `ETag` of the HTTP API.
 */
final readonly class ContentItem
{
    /**
     * @param string $type content type ID; it can name a type that no longer exists
     * @param Uuid|null $currentRevisionId null only if the column is null, which the application never writes
     * @param Uuid|null $publishedRevisionId always null in M1 (publishing is M2)
     */
    public function __construct(
        public Uuid $id,
        public Uuid $translationGroupId,
        public string $type,
        public ContentLocale $locale,
        public Slug $slug,
        public ?Uuid $currentRevisionId,
        public ?Uuid $publishedRevisionId,
        public int $lockVersion,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $updatedAt,
    ) {}
}
