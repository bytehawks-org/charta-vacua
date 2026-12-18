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
 * change (revise, publish, unpublish) and is the value of the `ETag` of the HTTP API.
 *
 * The state is derived, never stored (ADR-027 section 1): see {@see self::state()}.
 */
final readonly class ContentItem
{
    /**
     * @param string $type content type ID; it can name a type that no longer exists
     * @param Uuid|null $currentRevisionId null only if the column is null, which the application never writes
     * @param Uuid|null $publishedRevisionId the revision readers see; null while the item is a draft
     * @param \DateTimeImmutable|null $publishedAt set exactly when `$publishedRevisionId` is set
     * @param Uuid|null $publishedBy user that published; null for the operator and for an unpublished item
     * @param \DateTimeImmutable|null $firstPublishedAt set on the first publish and never cleared (the `delete_own` rule)
     * @param Uuid|null $ownerId author of the first revision (ADR-027 section 3), the owner for the `_own` permissions; null for M1 items and the operator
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
        public ?\DateTimeImmutable $publishedAt = null,
        public ?Uuid $publishedBy = null,
        public ?\DateTimeImmutable $firstPublishedAt = null,
        public ?Uuid $ownerId = null,
    ) {}

    /**
     * `draft` without a published revision, `published` when it is the current revision, else `published_with_changes`.
     */
    public function state(): ItemState
    {
        return match (true) {
            $this->publishedRevisionId === null => ItemState::Draft,
            $this->currentRevisionId !== null && $this->publishedRevisionId->equals($this->currentRevisionId) => ItemState::Published,
            default => ItemState::PublishedWithChanges,
        };
    }

    /** True once the item has been published, even if it is a draft again. */
    public function wasPublished(): bool
    {
        return $this->firstPublishedAt !== null;
    }
}
