<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Infrastructure\Persistence;

use ChartaVacua\Content\Document\DocumentHasher;
use ChartaVacua\Content\Domain\Content\Revision;
use ChartaVacua\Content\Domain\Content\RevisionRepository;
use ChartaVacua\Content\Domain\Content\RevisionSummary;
use ChartaVacua\Database\Connection;
use ChartaVacua\Database\Uuid;

/**
 * PostgreSQL implementation of {@see RevisionRepository} for `cv_content_revision`.
 *
 * Revisions are immutable (ADR-024 section 2): this class issues only reads and
 * the insert of a new row. A test checks that no statement here changes or
 * removes a row; rows go away only with the cascade of the item delete.
 *
 * The document is written in its canonical form (RFC 8785), so an empty `attrs`
 * stays `{}` in `jsonb`. Read back, PHP decodes it as an empty array again; the
 * hash of the canonical form is the same either way.
 */
final class PgRevisionRepository implements RevisionRepository
{
    private const string COLUMNS = 'id, item_id, number, title, fields, document, document_hash, created_at, author_id';
    private const string SUMMARY_COLUMNS = 'id, item_id, number, title, document_hash, created_at, author_id';

    public function __construct(private readonly Connection $connection) {}

    public function nextNumber(Uuid $itemId): int
    {
        $row = $this->connection->fetchOne('SELECT COALESCE(MAX(number), 0) + 1 AS next FROM cv_content_revision WHERE item_id = :item', ['item' => $itemId]);

        return (int) ($row['next'] ?? 1);
    }

    public function insert(Uuid $id, Uuid $itemId, int $number, string $title, array $fields, array $document, string $documentHash, ?Uuid $authorId = null): Revision
    {
        $row = $this->connection->fetchOne(
            'INSERT INTO cv_content_revision (id, item_id, number, title, fields, document, document_hash, author_id)
             VALUES (:id, :item, :number, :title, CAST(:fields AS jsonb), CAST(:document AS jsonb), :hash, :author)
             RETURNING ' . self::COLUMNS,
            [
                'id' => $id,
                'item' => $itemId,
                'number' => $number,
                'title' => $title,
                'fields' => $fields === [] ? '{}' : json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'document' => DocumentHasher::canonicalize($document),
                'hash' => $documentHash,
                'author' => $authorId,
            ],
        );
        if ($row === null) {
            throw new \LogicException('INSERT ... RETURNING returned no row.');
        }

        return self::hydrate($row);
    }

    public function find(Uuid $id): ?Revision
    {
        $row = $this->connection->fetchOne('SELECT ' . self::COLUMNS . ' FROM cv_content_revision WHERE id = :id', ['id' => $id]);

        return $row === null ? null : self::hydrate($row);
    }

    public function findByNumber(Uuid $itemId, int $number): ?Revision
    {
        $row = $this->connection->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM cv_content_revision WHERE item_id = :item AND number = :number',
            ['item' => $itemId, 'number' => $number],
        );

        return $row === null ? null : self::hydrate($row);
    }

    public function list(Uuid $itemId, ?int $afterNumber, int $limit): array
    {
        $rows = $this->connection->fetchAll(
            'SELECT ' . self::SUMMARY_COLUMNS . ' FROM cv_content_revision WHERE item_id = :item AND number > :after ORDER BY number LIMIT :limit',
            ['item' => $itemId, 'after' => $afterNumber ?? 0, 'limit' => $limit + 1],
        );

        return array_map(static fn(array $row): RevisionSummary => new RevisionSummary(
            Uuid::parse((string) $row['id']),
            Uuid::parse((string) $row['item_id']),
            (int) $row['number'],
            (string) $row['title'],
            (string) $row['document_hash'],
            new \DateTimeImmutable((string) $row['created_at']),
            $row['author_id'] === null ? null : Uuid::parse((string) $row['author_id']),
        ), $rows);
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private static function hydrate(array $row): Revision
    {
        /** @var array<array-key, mixed> $fields */
        $fields = json_decode((string) $row['fields'], true, 512, JSON_THROW_ON_ERROR);
        /** @var array<array-key, mixed> $document */
        $document = json_decode((string) $row['document'], true, 512, JSON_THROW_ON_ERROR);

        return new Revision(
            Uuid::parse((string) $row['id']),
            Uuid::parse((string) $row['item_id']),
            (int) $row['number'],
            (string) $row['title'],
            $fields,
            $document,
            (string) $row['document_hash'],
            new \DateTimeImmutable((string) $row['created_at']),
            $row['author_id'] === null ? null : Uuid::parse((string) $row['author_id']),
        );
    }
}
