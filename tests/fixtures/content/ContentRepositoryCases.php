<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Content;

use ChartaVacua\Content\Application\ContentRepositories;
use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Content\Document\DocumentHasher;
use ChartaVacua\Content\Domain\Content\ReadScope;
use ChartaVacua\Content\Domain\Locale\ContentLocale;
use ChartaVacua\Content\Domain\Slug\Slug;
use ChartaVacua\Content\Infrastructure\Persistence\PgRepositoryFactory;
use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ContentDatabase.php';
require_once __DIR__ . '/ContentKit.php';

/**
 * The PostgreSQL repositories of the content module on a real engine (ADR-024
 * section 2): constraints mapped to domain errors, the lock version guard,
 * cascade, pagination and revision immutability. Concrete classes name the engine.
 */
abstract class ContentRepositoryCases extends TestCase
{
    private static ?ContentDatabase $db = null;

    abstract protected static function dsnVariable(): string;

    public static function setUpBeforeClass(): void
    {
        self::$db = ContentDatabase::create(static::dsnVariable());
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->drop();
        self::$db = null;
    }

    protected function setUp(): void
    {
        self::db()->clear();
    }

    private static function db(): ContentDatabase
    {
        return self::$db ?? throw new \LogicException('No database.');
    }

    /**
     * Runs the work in one transaction with the repositories.
     *
     * @template T
     *
     * @param \Closure(ContentRepositories, Connection): T $work
     *
     * @return T
     */
    private static function tx(\Closure $work): mixed
    {
        $connection = self::db()->connection();

        return (new TransactionManager($connection))->run(static fn(Connection $c): mixed => $work((new PgRepositoryFactory())->create($c), $c));
    }

    /**
     * Stores an item with one revision and returns its IDs.
     *
     * @return array{item: Uuid, group: Uuid, revision: Uuid}
     */
    private static function store(string $type = 'core/article', string $locale = 'en', ?string $slug = null, ?Uuid $group = null): array
    {
        return self::tx(static function (ContentRepositories $r) use ($type, $locale, $slug, $group): array {
            $group ??= Uuid::generate();
            $r->items->createGroup($group);
            $revision = Uuid::generate();
            $item = $r->items->insert(Uuid::generate(), $group, $type, ContentLocale::fromString($locale), Slug::fromString($slug ?? 's-' . bin2hex(random_bytes(6))), $revision);
            $document = ContentKit::document();
            $r->revisions->insert($revision, $item->id, 1, 'First', ['summary' => 'x'], $document, DocumentHasher::hash($document));

            return ['item' => $item->id, 'group' => $group, 'revision' => $revision];
        });
    }

    #[Test]
    public function anItemAndItsRevisionRoundTrip(): void
    {
        $ids = self::store(slug: 'round-trip');
        $document = ContentKit::document('Ünï');

        $result = self::tx(static function (ContentRepositories $r) use ($ids, $document): array {
            $item = $r->items->find($ids['item']);
            self::assertNotNull($item);
            $r->items->pointTo($ids['item'], $ids['revision'], 0);

            return [$item, $r->revisions->find($ids['revision']), $document];
        });

        [$item, $revision] = $result;
        self::assertSame('core/article', $item->type);
        self::assertSame('en', $item->locale->value);
        self::assertSame('round-trip', $item->slug->value);
        self::assertSame(0, $item->lockVersion);
        self::assertNull($item->publishedRevisionId);
        self::assertNotNull($revision);
        self::assertSame(1, $revision->number);
        self::assertSame(['summary' => 'x'], $revision->fields);
        self::assertSame($revision->documentHash, DocumentHasher::hash($revision->document), 'The hash of the stored document stays the same after the jsonb round trip.');
        self::assertNull($revision->authorId);
    }

    #[Test]
    public function anEmptyAttrsObjectStaysAnObjectInJsonb(): void
    {
        $ids = self::store();

        $row = self::db()->connection()->fetchOne("SELECT jsonb_typeof(document #> '{blocks,0,attrs}') AS t, fields::text AS f FROM cv_content_revision WHERE id = :id", ['id' => $ids['revision']]);

        self::assertNotNull($row);
        self::assertSame('object', $row['t']);
    }

    #[Test]
    public function aNewRevisionWithEmptyFieldsStoresAnEmptyObject(): void
    {
        $group = Uuid::generate();
        $revisionId = Uuid::generate();
        $document = ContentKit::document();
        self::tx(static function (ContentRepositories $r) use ($group, $revisionId, $document): void {
            $r->items->createGroup($group);
            $item = $r->items->insert(Uuid::generate(), $group, 'core/page', ContentLocale::fromString('en'), Slug::fromString('empty-fields'), $revisionId);
            $r->revisions->insert($revisionId, $item->id, 1, 'T', [], $document, DocumentHasher::hash($document));
        });

        $row = self::db()->connection()->fetchOne('SELECT jsonb_typeof(fields) AS t FROM cv_content_revision WHERE id = :id', ['id' => $revisionId]);

        self::assertNotNull($row);
        self::assertSame('object', $row['t']);
    }

    #[Test]
    public function aSlugCollisionIsADomainErrorAndTheTransactionStaysUsable(): void
    {
        self::store(slug: 'taken');

        $code = self::tx(static function (ContentRepositories $r, Connection $c): string {
            $group = Uuid::generate();
            $r->items->createGroup($group);
            try {
                $r->items->insert(Uuid::generate(), $group, 'core/article', ContentLocale::fromString('en'), Slug::fromString('taken'), Uuid::generate());
            } catch (ContentException $e) {
                // The statement used ON CONFLICT, so the transaction is not aborted and can still run queries.
                self::assertNotNull($c->fetchOne('SELECT 1 AS ok'));

                return $e->contentCode->value;
            }

            return 'none';
        });

        self::assertSame(ContentErrorCode::SlugConflict->value, $code);
    }

    #[Test]
    public function theSameSlugInAnotherTypeOrLocaleIsAllowed(): void
    {
        self::store(slug: 'shared');
        self::store(type: 'core/page', slug: 'shared');
        self::store(locale: 'it', slug: 'shared');

        $row = self::db()->connection()->fetchOne("SELECT count(*) AS n FROM cv_content_item WHERE slug = 'shared'");

        self::assertNotNull($row);
        self::assertSame(3, $row['n']);
    }

    #[Test]
    public function aGroupHoldsOneItemPerLocale(): void
    {
        $first = self::store(locale: 'en');

        $code = self::tx(static function (ContentRepositories $r) use ($first): ?ContentErrorCode {
            try {
                $r->items->insert(Uuid::generate(), $first['group'], 'core/article', ContentLocale::fromString('en'), Slug::fromString('another-slug'), Uuid::generate());
            } catch (ContentException $e) {
                return $e->contentCode;
            }

            return null;
        });

        self::assertSame(ContentErrorCode::TranslationExists, $code);
        // A different locale joins the group.
        self::tx(static function (ContentRepositories $r) use ($first): void {
            $r->items->insert(Uuid::generate(), $first['group'], 'core/article', ContentLocale::fromString('it'), Slug::fromString('un-altro'), Uuid::generate());
        });
        $count = self::db()->connection()->fetchOne('SELECT count(*) AS n FROM cv_content_item WHERE translation_group_id = :g', ['g' => $first['group']]);
        self::assertNotNull($count);
        self::assertSame(2, $count['n']);
    }

    #[Test]
    public function lockGroupTellsWhetherTheGroupExists(): void
    {
        $ids = self::store();

        [$known, $unknown] = self::tx(static fn(ContentRepositories $r): array => [$r->items->lockGroup($ids['group']), $r->items->lockGroup(Uuid::generate())]);

        self::assertTrue($known);
        self::assertFalse($unknown);
    }

    #[Test]
    public function pointToNeedsTheExpectedLockVersionAndRaisesIt(): void
    {
        $ids = self::store();
        $newRevision = Uuid::generate();

        $result = self::tx(static fn(ContentRepositories $r): array => [
            $r->items->pointTo($ids['item'], $newRevision, 5),
            $r->items->pointTo($ids['item'], $newRevision, 0),
            $r->items->pointTo($ids['item'], Uuid::generate(), 0),
        ]);

        self::assertNull($result[0], 'A wrong version changes nothing.');
        self::assertNotNull($result[1]);
        self::assertSame(1, $result[1]->lockVersion);
        self::assertTrue($result[1]->currentRevisionId?->equals($newRevision));
        self::assertNull($result[2], 'The version moved on, so the old one is stale.');
    }

    #[Test]
    public function aRevisionNumberIsUniquePerItemAndNextNumberCountsOn(): void
    {
        $ids = self::store();

        $next = self::tx(static fn(ContentRepositories $r): int => $r->revisions->nextNumber($ids['item']));
        $other = self::tx(static fn(ContentRepositories $r): int => $r->revisions->nextNumber(Uuid::generate()));

        self::assertSame(2, $next);
        self::assertSame(1, $other);
        $this->expectException(\ChartaVacua\Database\DatabaseException::class);
        self::tx(static function (ContentRepositories $r) use ($ids): void {
            $document = ContentKit::document();
            $r->revisions->insert(Uuid::generate(), $ids['item'], 1, 'Duplicate', [], $document, DocumentHasher::hash($document));
        });
    }

    #[Test]
    public function deletingTheLastItemRemovesRevisionsAndGroup(): void
    {
        $ids = self::store();

        $deleted = self::tx(static fn(ContentRepositories $r): array => [$r->items->delete($ids['item'], 3), $r->items->delete($ids['item'], 0), $r->items->delete($ids['item'], 0)]);

        self::assertSame([false, true, false], $deleted);
        $c = self::db()->connection();
        self::assertSame(0, $c->fetchOne('SELECT count(*) AS n FROM cv_content_revision')['n'] ?? null);
        self::assertSame(0, $c->fetchOne('SELECT count(*) AS n FROM cv_content_translation_group')['n'] ?? null);
    }

    #[Test]
    public function deletingOneItemKeepsTheGroupOfItsTranslations(): void
    {
        $en = self::store(locale: 'en');
        self::tx(static function (ContentRepositories $r) use ($en): void {
            $r->items->insert(Uuid::generate(), $en['group'], 'core/article', ContentLocale::fromString('it'), Slug::fromString('tradotto'), Uuid::generate());
        });

        self::tx(static fn(ContentRepositories $r): bool => $r->items->delete($en['item'], 0));

        $c = self::db()->connection();
        self::assertSame(1, $c->fetchOne('SELECT count(*) AS n FROM cv_content_translation_group')['n'] ?? null);
        self::assertSame(1, $c->fetchOne('SELECT count(*) AS n FROM cv_content_item')['n'] ?? null);
    }

    #[Test]
    public function listPagesByIdWithFiltersAndOneRowOfLookahead(): void
    {
        $ids = [];
        for ($i = 0; $i < 5; ++$i) {
            $ids[] = self::store(type: $i % 2 === 0 ? 'core/article' : 'core/page', locale: $i === 4 ? 'it' : 'en')['item']->toString();
        }
        sort($ids);

        $all = self::tx(static fn(ContentRepositories $r): array => $r->items->list(null, null, null, null, 2, ReadScope::drafts()));
        self::assertCount(3, $all, 'limit + 1 rows come back.');
        self::assertSame([$ids[0], $ids[1], $ids[2]], array_map(static fn($i): string => $i->id->toString(), $all));

        $after = self::tx(static fn(ContentRepositories $r): array => $r->items->list(null, null, null, Uuid::parse($ids[1]), 10, ReadScope::drafts()));
        self::assertSame([$ids[2], $ids[3], $ids[4]], array_map(static fn($i): string => $i->id->toString(), $after));

        $pages = self::tx(static fn(ContentRepositories $r): array => $r->items->list('core/page', null, null, null, 10, ReadScope::drafts()));
        self::assertCount(2, $pages);
        $italian = self::tx(static fn(ContentRepositories $r): array => $r->items->list(null, ContentLocale::fromString('it'), null, null, 10, ReadScope::drafts()));
        self::assertCount(1, $italian);
        $group = self::tx(static fn(ContentRepositories $r): array => $r->items->list(null, null, $italian[0]->translationGroupId, null, 10, ReadScope::drafts()));
        self::assertCount(1, $group);
    }

    #[Test]
    public function aFilterValueIsBoundAndNeverInterpreted(): void
    {
        self::store();

        $rows = self::tx(static fn(ContentRepositories $r): array => $r->items->list("core/article' OR '1'='1", null, null, null, 10, ReadScope::drafts()));

        self::assertSame([], $rows);
    }

    #[Test]
    public function revisionsAreListedByNumberWithMetadataOnly(): void
    {
        $ids = self::store();
        self::tx(static function (ContentRepositories $r) use ($ids): void {
            for ($n = 2; $n <= 4; ++$n) {
                $document = ContentKit::document('v' . $n);
                $r->revisions->insert(Uuid::generate(), $ids['item'], $n, 'Title ' . $n, [], $document, DocumentHasher::hash($document));
            }
        });

        $first = self::tx(static fn(ContentRepositories $r): array => $r->revisions->list($ids['item'], null, 2));
        $rest = self::tx(static fn(ContentRepositories $r): array => $r->revisions->list($ids['item'], 2, 10));
        $one = self::tx(static fn(ContentRepositories $r) => $r->revisions->findByNumber($ids['item'], 3));
        $none = self::tx(static fn(ContentRepositories $r) => $r->revisions->findByNumber($ids['item'], 9));

        self::assertSame([1, 2, 3], array_map(static fn($s): int => $s->number, $first));
        self::assertSame([3, 4], array_map(static fn($s): int => $s->number, $rest));
        self::assertNotNull($one);
        self::assertSame('Title 3', $one->title);
        self::assertNull($none);
    }

    #[Test]
    public function theRevisionRepositoryHasNoStatementThatChangesOrRemovesRows(): void
    {
        $file = dirname(__DIR__, 3) . '/packages/content/src/Infrastructure/Persistence/PgRevisionRepository.php';
        $source = file_get_contents($file);
        self::assertIsString($source);

        $statements = [];
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $statements[] = $token[1];
            }
        }
        self::assertNotSame([], $statements);
        foreach ($statements as $literal) {
            self::assertDoesNotMatchRegularExpression('/\b(UPDATE|DELETE|TRUNCATE|MERGE)\b/i', $literal);
            self::assertDoesNotMatchRegularExpression('/ON\s+CONFLICT/i', $literal);
        }
    }
}
