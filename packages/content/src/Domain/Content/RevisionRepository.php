<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Domain\Content;

use ChartaVacua\Database\DatabaseException;
use ChartaVacua\Database\Uuid;

/**
 * Persistence contract for revisions (ADR-024 section 2).
 *
 * Revisions are immutable: this contract has no update and no delete. The rows
 * disappear only through the cascade when the item is deleted.
 */
interface RevisionRepository
{
    /**
     * Next revision number of an item (highest number plus one, 1 for none).
     * Call it after the item row is locked by {@see ItemRepository::pointTo()}.
     *
     * @throws DatabaseException
     */
    public function nextNumber(Uuid $itemId): int;

    /**
     * Stores a new revision. The caller has validated and normalized the content.
     *
     * @param array<array-key, mixed> $fields
     * @param array<array-key, mixed> $document normalized document
     *
     * @param Uuid|null $authorId the user that saved it; null for the operator (never the nil UUID). The author of revision 1 owns the item.
     *
     * @return Revision the stored revision (the creation time comes from the database)
     *
     * @throws DatabaseException
     */
    public function insert(Uuid $id, Uuid $itemId, int $number, string $title, array $fields, array $document, string $documentHash, ?Uuid $authorId = null): Revision;

    /**
     * @throws DatabaseException
     */
    public function find(Uuid $id): ?Revision;

    /**
     * @throws DatabaseException
     */
    public function findByNumber(Uuid $itemId, int $number): ?Revision;

    /**
     * Lists the revision metadata of an item ordered by number, after an optional number.
     *
     * @param int|null $afterNumber the last number of the previous page
     *
     * @return list<RevisionSummary> at most `$limit + 1` entries
     *
     * @throws DatabaseException
     */
    public function list(Uuid $itemId, ?int $afterNumber, int $limit): array;
}
