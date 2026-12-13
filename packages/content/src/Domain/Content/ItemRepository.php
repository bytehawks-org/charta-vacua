<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Domain\Content;

use ChartaVacua\Content\ContentException;
use ChartaVacua\Content\Domain\Locale\ContentLocale;
use ChartaVacua\Content\Domain\Slug\Slug;
use ChartaVacua\Database\DatabaseException;
use ChartaVacua\Database\Uuid;

/**
 * Persistence contract for content items and translation groups.
 *
 * An instance works on the connection of one transaction (see
 * {@see \ChartaVacua\Content\Application\ContentRepositoryFactory}); it never
 * opens or closes a transaction. Every implementation maps the unique and
 * foreign key constraints to domain errors and never leaks a stored value.
 */
interface ItemRepository
{
    /**
     * Creates a new, empty translation group.
     *
     * @throws DatabaseException
     */
    public function createGroup(Uuid $id): void;

    /**
     * Locks an existing group against deletion until the transaction ends.
     *
     * @return bool false when the group does not exist
     *
     * @throws DatabaseException
     */
    public function lockGroup(Uuid $id): bool;

    /**
     * Inserts an item with its current revision pointer. The revision row can be
     * inserted before or after: the two tables have no foreign key between them.
     * The timestamps come from the database.
     *
     * @return ContentItem the stored item (`lock_version` 0)
     *
     * @throws ContentException `content.slug.conflict` (type, locale and slug taken) or `content.translation.exists` (the group has the locale)
     * @throws DatabaseException
     */
    public function insert(Uuid $id, Uuid $translationGroupId, string $type, ContentLocale $locale, Slug $slug, Uuid $currentRevisionId): ContentItem;

    /**
     * @throws DatabaseException
     */
    public function find(Uuid $id): ?ContentItem;

    /**
     * Moves the current revision pointer and adds one to `lock_version`, only
     * when the stored `lock_version` is the expected one. The statement locks the
     * row, so two writers with the same expected version never both succeed.
     *
     * @return ContentItem|null the updated item, or null when no row has this ID and version
     *
     * @throws DatabaseException
     */
    public function pointTo(Uuid $id, Uuid $revisionId, int $expectedLockVersion): ?ContentItem;

    /**
     * Deletes the item and, through the cascade, its revisions; then deletes the
     * translation group when it has no other item. Only when the stored
     * `lock_version` is the expected one.
     *
     * @return bool false when no row has this ID and version
     *
     * @throws DatabaseException
     */
    public function delete(Uuid $id, int $expectedLockVersion): bool;

    /**
     * Lists items ordered by ID, after an optional cursor.
     *
     * @param Uuid|null $after the last ID of the previous page
     * @param int $limit the page size; one more row than the limit is not returned
     *
     * @return list<ContentItem> at most `$limit + 1` items, so the caller can tell if there is a next page
     *
     * @throws DatabaseException
     */
    public function list(?string $type, ?ContentLocale $locale, ?Uuid $translationGroupId, ?Uuid $after, int $limit): array;
}
