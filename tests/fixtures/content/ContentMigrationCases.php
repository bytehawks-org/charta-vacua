<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Content;

use ChartaVacua\Core\Application;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Tests\Fixtures\Core\ProjectRoot;
use ChartaVacua\Tests\Fixtures\Database\TestDatabase;
use ChartaVacua\Tests\TestSecretKey;
use Nyholm\Psr7\ServerRequest;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../database/TestDatabase.php';
require_once __DIR__ . '/../core/Support.php';

/**
 * The first content migration on a real engine (ADR-024 section 2): `migrate`
 * applies `charta/core` then `charta/content` through the composition root, and
 * the constraints are checked with real inserts. Concrete classes name the engine.
 */
abstract class ContentMigrationCases extends TestCase
{
    private ?TestDatabase $db = null;
    private ProjectRoot $project;

    abstract protected static function dsnVariable(): string;

    protected function setUp(): void
    {
        $this->db = TestDatabase::create(static::dsnVariable());
        $this->project = new ProjectRoot();
    }

    protected function tearDown(): void
    {
        $this->db?->drop();
        $this->project->remove();
        $this->db = null;
    }

    private function db(): TestDatabase
    {
        return $this->db ?? throw new \LogicException('No database.');
    }

    /**
     * @return array<string, string>
     */
    private function env(): array
    {
        $db = $this->db();

        return [
            'CHARTA_DATABASE__HOST' => $db->host(),
            'CHARTA_DATABASE__PORT' => (string) $db->port(),
            'CHARTA_DATABASE__NAME' => $db->name,
            'CHARTA_DATABASE__USER' => $db->user(),
            'CHARTA_DATABASE__PASSWORD' => $db->password(),
            ...TestSecretKey::env(),
        ];
    }

    /**
     * @param list<string> $argv
     *
     * @return array{int, string, string}
     */
    private function cli(array $argv): array
    {
        $out = fopen('php://memory', 'w+b');
        $err = fopen('php://memory', 'w+b');
        self::assertIsResource($out);
        self::assertIsResource($err);
        $code = (new Application($this->project->dir, $this->env(), static function (string $line): void {}))->runCli($argv, $out, $err);
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    private function migrate(): PDO
    {
        [$code, $out, $err] = $this->cli(['migrate']);
        self::assertSame(0, $code, $err);
        self::assertStringContainsString('charta/content', $out);

        return $this->db()->pdo();
    }

    private static function uuid(): string
    {
        return Uuid::generate()->toString();
    }

    private static function group(PDO $pdo): string
    {
        $id = self::uuid();
        $pdo->prepare('INSERT INTO cv_content_translation_group (id) VALUES (?)')->execute([$id]);

        return $id;
    }

    private static function item(PDO $pdo, string $group, string $type = 'core/page', string $locale = 'en', string $slug = 'hello'): string
    {
        $id = self::uuid();
        $pdo->prepare('INSERT INTO cv_content_item (id, translation_group_id, type, locale, slug) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $group, $type, $locale, $slug]);

        return $id;
    }

    private static function revision(PDO $pdo, string $item, int $number = 1, string $title = 'Title'): string
    {
        $id = self::uuid();
        $pdo->prepare('INSERT INTO cv_content_revision (id, item_id, number, title, fields, document, document_hash) VALUES (?, ?, ?, ?, ?::jsonb, ?::jsonb, ?)')
            ->execute([$id, $item, $number, $title, '{"summary":"s"}', '{"format":"charta.content","version":1,"blocks":[]}', str_repeat('a', 64)]);

        return $id;
    }

    private static function assertSqlState(string $expected, \Closure $statement): void
    {
        try {
            $statement();
            self::fail('Expected a database error with SQLSTATE ' . $expected . '.');
        } catch (PDOException $e) {
            self::assertSame($expected, $e->errorInfo[0] ?? null, $e->getMessage());
        }
    }

    private static function scalar(PDO $pdo, string $sql): mixed
    {
        $statement = $pdo->query($sql);
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }

    private static function rowCount(PDO $pdo, string $sql): int
    {
        $value = self::scalar($pdo, $sql);
        self::assertTrue(is_int($value) || is_string($value));

        return max(0, (int) $value);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function rows(PDO $pdo, string $sql): array
    {
        $statement = $pdo->query($sql);
        self::assertNotFalse($statement);

        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            self::assertIsArray($row);
            $typed = [];
            foreach ($row as $name => $value) {
                $typed[(string) $name] = $value;
            }
            $rows[] = $typed;
        }

        return $rows;
    }

    /**
     * @return list<mixed>
     */
    private static function column(PDO $pdo, string $sql): array
    {
        $statement = $pdo->query($sql);
        self::assertNotFalse($statement);

        return array_values($statement->fetchAll(PDO::FETCH_COLUMN));
    }

    #[Test]
    public function migrateAppliesCoreThenContentAndALaterRunIsEmpty(): void
    {
        $pdo = $this->migrate();

        $rows = self::rows($pdo, 'SELECT owner, version FROM cv_core_migration ORDER BY owner, version');
        // `charta/identity` migrates before `charta/content` (content requires it); the rows are ordered by owner.
        self::assertCount(9, $rows);
        self::assertSame('charta/content', $rows[0]['owner']);
        self::assertSame(1, (int) (is_scalar($rows[0]['version']) ? $rows[0]['version'] : -1));
        self::assertSame('charta/content', $rows[1]['owner']);
        self::assertSame(2, (int) (is_scalar($rows[1]['version']) ? $rows[1]['version'] : -1));
        self::assertSame('charta/identity', $rows[2]['owner']);
        self::assertSame(1, (int) (is_scalar($rows[2]['version']) ? $rows[2]['version'] : -1));
        self::assertSame('charta/identity', $rows[3]['owner']);
        self::assertSame(2, (int) (is_scalar($rows[3]['version']) ? $rows[3]['version'] : -1));
        self::assertSame('charta/identity', $rows[4]['owner']);
        self::assertSame(3, (int) (is_scalar($rows[4]['version']) ? $rows[4]['version'] : -1));
        self::assertSame('charta/identity', $rows[5]['owner']);
        self::assertSame(4, (int) (is_scalar($rows[5]['version']) ? $rows[5]['version'] : -1));
        self::assertSame('charta/identity', $rows[6]['owner']);
        self::assertSame(5, (int) (is_scalar($rows[6]['version']) ? $rows[6]['version'] : -1));
        self::assertSame('charta/identity', $rows[7]['owner']);
        self::assertSame(6, (int) (is_scalar($rows[7]['version']) ? $rows[7]['version'] : -1));
        self::assertSame('charta/identity', $rows[8]['owner']);
        self::assertSame(7, (int) (is_scalar($rows[8]['version']) ? $rows[8]['version'] : -1));

        [$code, $out] = $this->cli(['migrate']);
        self::assertSame(0, $code);
        self::assertStringContainsString('No pending migrations.', $out);

        [$code, $out] = $this->cli(['migrate:status']);
        self::assertSame(0, $code);
        self::assertMatchesRegularExpression('/charta\/content\s+0*1\s+create_content\s+\S+/', $out);
    }

    #[Test]
    public function readinessNeedsTheContentMigration(): void
    {
        $app = new Application($this->project->dir, $this->env(), static function (string $line): void {});
        self::assertSame(503, $app->handleHttp(new ServerRequest('GET', '/readyz'))->getStatusCode(), 'A pending content migration is not ready.');

        $this->migrate();

        $ready = new Application($this->project->dir, $this->env(), static function (string $line): void {});
        self::assertSame(200, $ready->handleHttp(new ServerRequest('GET', '/readyz'))->getStatusCode());
    }

    #[Test]
    public function createsTheThreeTablesWithTimestamptzAndJsonbColumns(): void
    {
        $pdo = $this->migrate();

        $tables = self::column($pdo, "SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_name LIKE 'cv_content_%' ORDER BY table_name");
        self::assertSame(['cv_content_audit', 'cv_content_item', 'cv_content_revision', 'cv_content_translation_group'], $tables);

        $types = [];
        foreach (self::rows($pdo, "SELECT table_name || '.' || column_name AS c, data_type FROM information_schema.columns WHERE table_name LIKE 'cv_content_%' AND data_type IN ('timestamp with time zone', 'jsonb', 'uuid', 'bigint')") as $row) {
            $types[is_string($row['c']) ? $row['c'] : ''] = $row['data_type'];
        }
        foreach (['cv_content_item.created_at', 'cv_content_item.updated_at', 'cv_content_revision.created_at', 'cv_content_translation_group.created_at'] as $column) {
            self::assertSame('timestamp with time zone', $types[$column] ?? null, $column);
        }
        self::assertSame('jsonb', $types['cv_content_revision.fields'] ?? null);
        self::assertSame('jsonb', $types['cv_content_revision.document'] ?? null);
        self::assertSame('uuid', $types['cv_content_item.id'] ?? null);
        self::assertSame('uuid', $types['cv_content_revision.author_id'] ?? null);
        self::assertSame('bigint', $types['cv_content_item.lock_version'] ?? null);
    }

    #[Test]
    public function createsNoTrigger(): void
    {
        $pdo = $this->migrate();

        self::assertSame(0, self::rowCount($pdo, "SELECT count(*) FROM information_schema.triggers WHERE event_object_table LIKE 'cv_content_%'"));
    }

    #[Test]
    public function createsTheListingIndexes(): void
    {
        $pdo = $this->migrate();

        $indexes = self::column($pdo, "SELECT indexname FROM pg_indexes WHERE tablename = 'cv_content_item' ORDER BY indexname");

        foreach (['cv_content_item_type_id_idx', 'cv_content_item_locale_id_idx', 'cv_content_item_group_id_idx'] as $name) {
            self::assertContains($name, $indexes);
        }
    }

    #[Test]
    public function aSlugIsUniquePerTypeAndLocale(): void
    {
        $pdo = $this->migrate();
        self::item($pdo, self::group($pdo), 'core/page', 'en', 'hello');

        self::assertSqlState('23505', fn() => self::item($pdo, self::group($pdo), 'core/page', 'en', 'hello'));
        // The same slug is free in another locale and in another type.
        self::item($pdo, self::group($pdo), 'core/page', 'it', 'hello');
        self::item($pdo, self::group($pdo), 'core/article', 'en', 'hello');
        self::assertSame(3, self::rowCount($pdo, 'SELECT count(*) FROM cv_content_item'));
    }

    #[Test]
    public function aTranslationGroupHasOneItemPerLocale(): void
    {
        $pdo = $this->migrate();
        $group = self::group($pdo);
        self::item($pdo, $group, 'core/page', 'en', 'hello');
        self::item($pdo, $group, 'core/page', 'it', 'ciao');

        self::assertSqlState('23505', fn() => self::item($pdo, $group, 'core/page', 'en', 'other'));
    }

    #[Test]
    public function anItemNeedsAnExistingGroup(): void
    {
        $pdo = $this->migrate();

        self::assertSqlState('23503', fn() => self::item($pdo, self::uuid()));
    }

    #[Test]
    public function aGroupWithItemsCannotBeDeleted(): void
    {
        $pdo = $this->migrate();
        $group = self::group($pdo);
        self::item($pdo, $group);

        self::assertSqlState('23503', fn() => $pdo->prepare('DELETE FROM cv_content_translation_group WHERE id = ?')->execute([$group]));
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function badItemValues(): iterable
    {
        yield 'empty type' => ['', 'en', 'hello', '23514'];
        yield 'empty locale' => ['core/page', '', 'hello', '23514'];
        yield 'empty slug' => ['core/page', 'en', '', '23514'];
        yield 'slug over 200 bytes' => ['core/page', 'en', str_repeat('a', 201), '23514'];
    }

    #[Test]
    #[DataProvider('badItemValues')]
    public function rejectsAnItemThatBreaksACheck(string $type, string $locale, string $slug, string $state): void
    {
        $pdo = $this->migrate();
        $group = self::group($pdo);

        self::assertSqlState($state, fn() => self::item($pdo, $group, $type, $locale, $slug));
    }

    #[Test]
    public function acceptsASlugOfTwoHundredBytes(): void
    {
        $pdo = $this->migrate();

        self::item($pdo, self::group($pdo), 'core/page', 'en', str_repeat('è', 100));

        self::assertSame(1, self::rowCount($pdo, 'SELECT count(*) FROM cv_content_item'));
    }

    #[Test]
    public function aNegativeLockVersionIsRejectedAndTheDefaultIsZero(): void
    {
        $pdo = $this->migrate();
        $item = self::item($pdo, self::group($pdo));

        self::assertSame(0, self::rowCount($pdo, "SELECT lock_version FROM cv_content_item WHERE id = '" . $item . "'"));
        self::assertSqlState('23514', fn() => $pdo->exec("UPDATE cv_content_item SET lock_version = -1 WHERE id = '" . $item . "'"));
    }

    #[Test]
    public function aRevisionNumberIsUniquePerItemAndAtLeastOne(): void
    {
        $pdo = $this->migrate();
        $item = self::item($pdo, self::group($pdo));
        self::revision($pdo, $item, 1);
        self::revision($pdo, $item, 2);

        self::assertSqlState('23505', fn() => self::revision($pdo, $item, 2));
        self::assertSqlState('23514', fn() => self::revision($pdo, $item, 0));
        self::assertSqlState('23514', fn() => self::revision($pdo, $item, 3, ''));
        // Another item has its own numbering.
        self::revision($pdo, self::item($pdo, self::group($pdo), 'core/page', 'en', 'other'), 1);
    }

    #[Test]
    public function aRevisionNeedsAnExistingItem(): void
    {
        $pdo = $this->migrate();

        self::assertSqlState('23503', fn() => self::revision($pdo, self::uuid()));
    }

    #[Test]
    public function deletingAnItemDeletesItsRevisionsAndOnlyThose(): void
    {
        $pdo = $this->migrate();
        $group = self::group($pdo);
        $item = self::item($pdo, $group, 'core/page', 'en', 'one');
        $other = self::item($pdo, $group, 'core/page', 'it', 'uno');
        self::revision($pdo, $item, 1);
        self::revision($pdo, $item, 2);
        self::revision($pdo, $other, 1);

        $pdo->prepare('DELETE FROM cv_content_item WHERE id = ?')->execute([$item]);

        self::assertSame(1, self::rowCount($pdo, 'SELECT count(*) FROM cv_content_revision'));
        self::assertSame(1, self::rowCount($pdo, "SELECT count(*) FROM cv_content_revision WHERE item_id = '" . $other . "'"));
    }

    #[Test]
    public function storesJsonbAndNullablePointers(): void
    {
        $pdo = $this->migrate();
        $item = self::item($pdo, self::group($pdo));
        self::revision($pdo, $item);

        self::assertSame('s', self::scalar($pdo, "SELECT fields->>'summary' FROM cv_content_revision"));
        self::assertNull(self::scalar($pdo, 'SELECT author_id FROM cv_content_revision'));
        self::assertNull(self::scalar($pdo, 'SELECT current_revision_id FROM cv_content_item'));
        self::assertNull(self::scalar($pdo, 'SELECT published_revision_id FROM cv_content_item'));
    }

    #[Test]
    public function aGroupMayBeDeletedAfterItsLastItem(): void
    {
        $pdo = $this->migrate();
        $group = self::group($pdo);
        $item = self::item($pdo, $group);

        $pdo->prepare('DELETE FROM cv_content_item WHERE id = ?')->execute([$item]);
        $pdo->prepare('DELETE FROM cv_content_translation_group WHERE id = ?')->execute([$group]);

        self::assertSame(0, self::rowCount($pdo, 'SELECT count(*) FROM cv_content_translation_group'));
    }
    // ------------------------------------------------------------- migration 0002 (publishing, ADR-027)

    #[Test]
    public function publishingColumnsAreAdditiveAndNullable(): void
    {
        $pdo = $this->migrate();
        $item = self::item($pdo, self::group($pdo));

        $row = self::rows($pdo, "SELECT published_at, published_by, first_published_at FROM cv_content_item WHERE id = '" . $item . "'")[0];
        self::assertSame([null, null, null], array_values($row), 'An item written without the new columns is a never-published draft.');
        $types = [];
        foreach (self::rows($pdo, "SELECT column_name, data_type FROM information_schema.columns WHERE table_name = 'cv_content_item' AND column_name IN ('published_at', 'published_by', 'first_published_at')") as $column) {
            self::assertIsString($column['column_name']);
            self::assertIsString($column['data_type']);
            $types[$column['column_name']] = $column['data_type'];
        }
        ksort($types);
        self::assertSame(['first_published_at' => 'timestamp with time zone', 'published_at' => 'timestamp with time zone', 'published_by' => 'uuid'], $types);
    }

    #[Test]
    public function aPublishedPointerNeedsATimeAndTheFirstPublicationTime(): void
    {
        $pdo = $this->migrate();
        $item = self::item($pdo, self::group($pdo));
        $revision = self::revision($pdo, $item);

        // The pointer without published_at violates the pair constraint.
        self::assertSqlState('23514', fn() => $pdo->exec("UPDATE cv_content_item SET published_revision_id = '" . $revision . "' WHERE id = '" . $item . "'"));
        // published_at without the pointer violates it too.
        self::assertSqlState('23514', fn() => $pdo->exec("UPDATE cv_content_item SET published_at = now() WHERE id = '" . $item . "'"));
        // The pointer and the time without first_published_at violate the first-publication constraint.
        self::assertSqlState('23514', fn() => $pdo->exec("UPDATE cv_content_item SET published_revision_id = '" . $revision . "', published_at = now() WHERE id = '" . $item . "'"));
        // A publisher without a publication is refused.
        self::assertSqlState('23514', fn() => $pdo->exec("UPDATE cv_content_item SET published_by = '" . self::uuid() . "' WHERE id = '" . $item . "'"));

        $pdo->exec("UPDATE cv_content_item SET published_revision_id = '" . $revision . "', published_at = now(), first_published_at = now() WHERE id = '" . $item . "'");
        self::assertSame($revision, self::scalar($pdo, 'SELECT published_revision_id FROM cv_content_item'));
        // After an unpublish the first publication time may stay.
        $pdo->exec("UPDATE cv_content_item SET published_revision_id = NULL, published_at = NULL WHERE id = '" . $item . "'");
        self::assertNotNull(self::scalar($pdo, 'SELECT first_published_at FROM cv_content_item'));
    }

    #[Test]
    public function thePublishedRevisionMustBelongToTheSameItem(): void
    {
        $pdo = $this->migrate();
        $group = self::group($pdo);
        $item = self::item($pdo, $group, 'core/page', 'en', 'one');
        $other = self::item($pdo, $group, 'core/page', 'it', 'uno');
        self::revision($pdo, $item);
        $foreign = self::revision($pdo, $other);

        self::assertSqlState('23503', fn() => $pdo->exec("UPDATE cv_content_item SET published_revision_id = '" . $foreign . "', published_at = now(), first_published_at = now() WHERE id = '" . $item . "'"));
        self::assertSqlState('23503', fn() => $pdo->exec("UPDATE cv_content_item SET published_revision_id = '" . self::uuid() . "', published_at = now(), first_published_at = now() WHERE id = '" . $item . "'"));
    }

    #[Test]
    public function aPublishedItemCanBeDeletedWithItsRevisions(): void
    {
        $pdo = $this->migrate();
        $item = self::item($pdo, self::group($pdo));
        $revision = self::revision($pdo, $item);
        $pdo->exec("UPDATE cv_content_item SET published_revision_id = '" . $revision . "', published_at = now(), first_published_at = now() WHERE id = '" . $item . "'");

        $pdo->prepare('DELETE FROM cv_content_item WHERE id = ?')->execute([$item]);

        self::assertSame(0, self::rowCount($pdo, 'SELECT count(*) FROM cv_content_revision'), 'The published pointer must not block the delete cascade.');
    }

    #[Test]
    public function theAuditTableIsAppendOnlyByContractAndHasNoForeignKey(): void
    {
        $pdo = $this->migrate();

        self::assertSame(0, self::rowCount($pdo, "SELECT count(*) FROM pg_constraint WHERE conrelid = 'cv_content_audit'::regclass AND contype = 'f'"), 'An audit row must outlive the item it names (ADR-012).');
        self::assertSame(0, self::rowCount($pdo, "SELECT count(*) FROM information_schema.triggers WHERE event_object_table = 'cv_content_audit'"));
    }
}
