<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Infrastructure\Persistence;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Content\Domain\Content\ContentItem;
use ChartaVacua\Content\Domain\Content\ItemRepository;
use ChartaVacua\Content\Domain\Locale\ContentLocale;
use ChartaVacua\Content\Domain\Slug\Slug;
use ChartaVacua\Database\Connection;
use ChartaVacua\Database\Uuid;

/**
 * PostgreSQL implementation of {@see ItemRepository} for the tables
 * `cv_content_translation_group` and `cv_content_item`.
 *
 * Every statement is a constant string with bound values; the only dynamic part
 * of the list query is a join of fixed condition fragments. Unique violations
 * are found with `ON CONFLICT DO NOTHING` and a follow-up query, because a
 * failed statement would abort the transaction and the driver error carries
 * no constraint name by design. This works at the default isolation level
 * (read committed): a conflicting insert of another transaction is waited for.
 */
final class PgItemRepository implements ItemRepository
{
    private const string COLUMNS = 'id, translation_group_id, type, locale, slug, current_revision_id, published_revision_id, lock_version, created_at, updated_at';

    public function __construct(private readonly Connection $connection) {}

    public function createGroup(Uuid $id): void
    {
        $this->connection->execute('INSERT INTO cv_content_translation_group (id) VALUES (:id)', ['id' => $id]);
    }

    public function lockGroup(Uuid $id): bool
    {
        return $this->connection->fetchOne('SELECT id FROM cv_content_translation_group WHERE id = :id FOR SHARE', ['id' => $id]) !== null;
    }

    public function insert(Uuid $id, Uuid $translationGroupId, string $type, ContentLocale $locale, Slug $slug, Uuid $currentRevisionId): ContentItem
    {
        $row = $this->connection->fetchOne(
            'INSERT INTO cv_content_item (id, translation_group_id, type, locale, slug, current_revision_id, lock_version)
             VALUES (:id, :group, :type, :locale, :slug, :revision, 0)
             ON CONFLICT DO NOTHING
             RETURNING ' . self::COLUMNS,
            ['id' => $id, 'group' => $translationGroupId, 'type' => $type, 'locale' => $locale->value, 'slug' => $slug->value, 'revision' => $currentRevisionId],
        );
        if ($row !== null) {
            return self::hydrate($row);
        }

        $taken = $this->connection->fetchOne(
            'SELECT 1 AS found FROM cv_content_item WHERE type = :type AND locale = :locale AND slug = :slug',
            ['type' => $type, 'locale' => $locale->value, 'slug' => $slug->value],
        );
        if ($taken !== null) {
            throw new ContentException(ContentErrorCode::SlugConflict, 'The slug is already used by another item of this type and locale.');
        }

        throw new ContentException(ContentErrorCode::TranslationExists, 'The translation group already has an item in this locale.');
    }

    public function find(Uuid $id): ?ContentItem
    {
        $row = $this->connection->fetchOne('SELECT ' . self::COLUMNS . ' FROM cv_content_item WHERE id = :id', ['id' => $id]);

        return $row === null ? null : self::hydrate($row);
    }

    public function pointTo(Uuid $id, Uuid $revisionId, int $expectedLockVersion): ?ContentItem
    {
        $row = $this->connection->fetchOne(
            'UPDATE cv_content_item
                SET current_revision_id = :revision, lock_version = lock_version + 1, updated_at = now()
              WHERE id = :id AND lock_version = :expected
          RETURNING ' . self::COLUMNS,
            ['id' => $id, 'revision' => $revisionId, 'expected' => $expectedLockVersion],
        );

        return $row === null ? null : self::hydrate($row);
    }

    public function delete(Uuid $id, int $expectedLockVersion): bool
    {
        $row = $this->connection->fetchOne(
            'DELETE FROM cv_content_item WHERE id = :id AND lock_version = :expected RETURNING translation_group_id',
            ['id' => $id, 'expected' => $expectedLockVersion],
        );
        if ($row === null) {
            return false;
        }
        // The group lives as long as it has an item. A concurrent insert into the group holds a share lock on it (lockGroup), so this delete waits for it.
        $this->connection->execute(
            'DELETE FROM cv_content_translation_group g
              WHERE g.id = :group AND NOT EXISTS (SELECT 1 FROM cv_content_item i WHERE i.translation_group_id = g.id)',
            ['group' => (string) $row['translation_group_id']],
        );

        return true;
    }

    public function list(?string $type, ?ContentLocale $locale, ?Uuid $translationGroupId, ?Uuid $after, int $limit): array
    {
        $where = [];
        $params = [];
        if ($type !== null) {
            $where[] = 'type = :type';
            $params['type'] = $type;
        }
        if ($locale !== null) {
            $where[] = 'locale = :locale';
            $params['locale'] = $locale->value;
        }
        if ($translationGroupId !== null) {
            $where[] = 'translation_group_id = :group';
            $params['group'] = $translationGroupId;
        }
        if ($after !== null) {
            $where[] = 'id > :after';
            $params['after'] = $after;
        }
        $params['limit'] = $limit + 1;

        $rows = $this->connection->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM cv_content_item' . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where)) . ' ORDER BY id LIMIT :limit',
            $params,
        );

        return array_map(self::hydrate(...), $rows);
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private static function hydrate(array $row): ContentItem
    {
        $current = $row['current_revision_id'];
        $published = $row['published_revision_id'];

        return new ContentItem(
            Uuid::parse((string) $row['id']),
            Uuid::parse((string) $row['translation_group_id']),
            (string) $row['type'],
            ContentLocale::fromString((string) $row['locale']),
            Slug::fromString((string) $row['slug']),
            $current === null ? null : Uuid::parse((string) $current),
            $published === null ? null : Uuid::parse((string) $published),
            (int) $row['lock_version'],
            new \DateTimeImmutable((string) $row['created_at']),
            new \DateTimeImmutable((string) $row['updated_at']),
        );
    }
}
