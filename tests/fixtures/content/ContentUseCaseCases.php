<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Content;

use ChartaVacua\Content\Application\ContentUseCases;
use ChartaVacua\Content\Application\ValidationFailedException;
use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Content\Document\CanonicalJson;
use ChartaVacua\Content\Document\DocumentHasher;
use ChartaVacua\Content\Domain\Pagination\PageRequest;
use ChartaVacua\Content\Domain\Type\ContentTypeRegistry;
use ChartaVacua\Database\PdoConnection;
use ChartaVacua\Database\TransactionalConnection;
use ChartaVacua\Database\Uuid;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ContentDatabase.php';
require_once __DIR__ . '/ContentKit.php';

/**
 * Records every statement that passes through, for the immutability test.
 */
final class RecordingConnection implements TransactionalConnection
{
    /** @var list<string> */
    public array $statements = [];

    public function __construct(private readonly PdoConnection $inner) {}

    public function execute(string $sql, array $params = []): int
    {
        $this->statements[] = $sql;

        return $this->inner->execute($sql, $params);
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $this->statements[] = $sql;

        return $this->inner->fetchAll($sql, $params);
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        $this->statements[] = $sql;

        return $this->inner->fetchOne($sql, $params);
    }

    public function begin(): void
    {
        $this->inner->begin();
    }

    public function commit(): void
    {
        $this->inner->commit();
    }

    public function rollBack(): void
    {
        $this->inner->rollBack();
    }

    public function inTransaction(): bool
    {
        return $this->inner->inTransaction();
    }
}

/**
 * The content use cases on a real engine (ADR-024 sections 2, 4, 6): every
 * use case owns its transaction. Concrete classes name the engine.
 */
abstract class ContentUseCaseCases extends TestCase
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

    private static function useCases(?TransactionalConnection $connection = null, ?ContentTypeRegistry $types = null): ContentUseCases
    {
        return ContentKit::useCases($connection ?? self::db()->connection(), $types);
    }

    private static function rows(string $table): int
    {
        $row = self::db()->connection()->fetchOne('SELECT count(*) AS n FROM ' . $table);
        self::assertNotNull($row);
        self::assertIsInt($row['n']);

        return $row['n'];
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function create(array $body): \ChartaVacua\Content\Application\ContentView
    {
        $u = self::useCases();

        return $u->create->execute(ContentKit::operator(), $u->parser->parseCreate($body));
    }

    // ---------------------------------------------------------------- create

    #[Test]
    public function createStoresTheItemAndRevisionOneWithANormalizedDocument(): void
    {
        $decomposed = "Cafe\u{0301}";
        $view = self::create(ContentKit::createBody(['slug' => 'created', 'document' => ContentKit::document($decomposed)]));

        self::assertSame('core/article', $view->item->type);
        self::assertSame('created', $view->item->slug->value);
        self::assertSame(0, $view->item->lockVersion);
        self::assertSame(1, $view->revision->number);
        self::assertTrue($view->item->currentRevisionId?->equals($view->revision->id));
        self::assertSame("Caf\u{00E9}", ContentKit::at($view->revision->document, 'blocks', 0, 'text', 0, 't'), 'The text is stored in NFC.');
        self::assertSame(DocumentHasher::hash($view->revision->document), $view->revision->documentHash);
        $read = self::useCases()->get->execute(ContentKit::operator(), $view->item->id);
        self::assertSame($view->revision->documentHash, $read->revision->documentHash);
    }

    #[Test]
    public function createDerivesTheSlugFromTheTitleWhenNoneIsGiven(): void
    {
        $body = ContentKit::createBody(['title' => 'Hello, World!']);
        unset($body['slug']);

        $view = self::create($body);

        self::assertSame('hello-world', $view->item->slug->value);
    }

    #[Test]
    public function createRejectsAnUnknownTypeADisallowedLocaleAndABadSlugWithoutWritingAnything(): void
    {
        $codes = [];
        foreach ([['type' => 'core/nothing'], ['locale' => 'fr'], ['locale' => 'not a tag'], ['slug' => 'Bad Slug'], ['slug' => '']] as $override) {
            try {
                self::create(ContentKit::createBody($override));
                $codes[] = 'none';
            } catch (ContentException $e) {
                $codes[] = $e->contentCode->value;
            }
        }

        self::assertSame(['content.type.unknown', 'content.locale.not_allowed', 'content.locale.invalid', 'content.slug.invalid', 'content.slug.empty'], $codes);
        self::assertSame(0, self::rows('cv_content_item'));
        self::assertSame(0, self::rows('cv_content_translation_group'));
    }

    #[Test]
    public function createReportsAllFieldAndDocumentViolationsWithPointersAndNoValues(): void
    {
        $document = ContentKit::document();
        $document['blocks'][] = ['id' => Uuid::generate()->toString(), 'type' => 'core/heading', 'v' => 1, 'attrs' => ['level' => 1], 'text' => [['t' => 'secret-heading-value']]];
        $document['blocks'][] = ['id' => Uuid::generate()->toString(), 'type' => 'core/list-item', 'v' => 1, 'attrs' => [], 'text' => []];

        try {
            self::create(ContentKit::createBody(['fields' => ['summary' => str_repeat('x', 501), 'nope' => 'secret-field-value'], 'document' => $document]));
            self::fail('A validation failure was expected.');
        } catch (ValidationFailedException $e) {
            $found = [];
            foreach ($e->violations as $violation) {
                $found[$violation->pointer] = $violation->code;
            }
            self::assertSame('field.max_length', $found['/fields/summary'] ?? null);
            self::assertSame('field.unknown', $found['/fields/nope'] ?? null);
            self::assertArrayHasKey('/document/blocks/1/attrs/level', $found);
            self::assertSame('document.block.not_allowed_in_type', $found['/document/blocks/2/type'] ?? null);
            self::assertStringNotContainsString('secret', serialize($e->violations), 'A violation never carries a submitted value.');
        }
        self::assertSame(0, self::rows('cv_content_item'));
    }

    #[Test]
    public function createKeepsABlockOfAnUnknownTypeUntouched(): void
    {
        $document = ContentKit::document();
        $document['blocks'][] = ['id' => Uuid::generate()->toString(), 'type' => 'acme/widget', 'v' => 3, 'attrs' => ['size' => 'xl', 'tags' => ['a', 'b']], 'payload' => ['x' => 1]];

        $view = self::create(ContentKit::createBody(['document' => $document]));
        $read = self::useCases()->get->execute(ContentKit::operator(), $view->item->id);

        // jsonb does not keep the key order, so compare the canonical forms.
        self::assertSame(CanonicalJson::encode($document['blocks'][1]), CanonicalJson::encode(ContentKit::at($read->revision->document, 'blocks', 1)));
    }

    #[Test]
    public function createRejectsANulCharacterThatJsonbCannotStore(): void
    {
        try {
            self::create(ContentKit::createBody(['fields' => ['summary' => "a\0b"]]));
            self::fail('A validation failure was expected.');
        } catch (ValidationFailedException $e) {
            self::assertSame('/fields/summary', $e->violations[0]->pointer);
        }
    }

    #[Test]
    public function aSlugCollisionLeavesNoGroupBehind(): void
    {
        self::create(ContentKit::createBody(['slug' => 'dup']));

        try {
            self::create(ContentKit::createBody(['slug' => 'dup']));
            self::fail('A conflict was expected.');
        } catch (ContentException $e) {
            self::assertSame(ContentErrorCode::SlugConflict, $e->contentCode);
        }

        self::assertSame(1, self::rows('cv_content_translation_group'), 'The failed create rolled its new group back.');
        self::assertSame(1, self::rows('cv_content_item'));
        self::assertSame(1, self::rows('cv_content_revision'));
    }

    #[Test]
    public function aTranslationJoinsAnExistingGroupOncePerLocale(): void
    {
        $en = self::create(ContentKit::createBody(['locale' => 'en']));
        $group = $en->item->translationGroupId->toString();

        $it = self::create(ContentKit::createBody(['locale' => 'it', 'translationGroupId' => $group]));
        self::assertTrue($it->item->translationGroupId->equals($en->item->translationGroupId));

        foreach ([['locale' => 'it', 'code' => ContentErrorCode::TranslationExists], ['locale' => 'en', 'code' => ContentErrorCode::TranslationExists]] as $case) {
            try {
                self::create(ContentKit::createBody(['locale' => $case['locale'], 'translationGroupId' => $group]));
                self::fail('A conflict was expected.');
            } catch (ContentException $e) {
                self::assertSame($case['code'], $e->contentCode);
            }
        }
        self::assertSame(1, self::rows('cv_content_translation_group'));
        self::assertSame(2, self::rows('cv_content_item'));
    }

    #[Test]
    public function aTranslationGroupThatDoesNotExistIsRejected(): void
    {
        try {
            self::create(ContentKit::createBody(['translationGroupId' => Uuid::generate()->toString()]));
            self::fail('An error was expected.');
        } catch (ContentException $e) {
            self::assertSame(ContentErrorCode::TranslationGroupUnknown, $e->contentCode);
        }
        self::assertSame(0, self::rows('cv_content_item'));
    }

    // ---------------------------------------------------------------- revise

    #[Test]
    public function reviseSavesTheNextRevisionMovesThePointerAndRaisesTheLockVersion(): void
    {
        $first = self::create(ContentKit::createBody());
        $u = self::useCases();

        $second = $u->revise->execute(ContentKit::operator(), $first->item->id, 0, $u->parser->parseRevision(['title' => 'Second', 'document' => ContentKit::document('two')]));
        $third = $u->revise->execute(ContentKit::operator(), $first->item->id, 1, $u->parser->parseRevision(['title' => 'Third', 'fields' => ['summary' => 's'], 'document' => ContentKit::document('three')]));

        self::assertSame([2, 3], [$second->revision->number, $third->revision->number]);
        self::assertSame([1, 2], [$second->item->lockVersion, $third->item->lockVersion]);
        $current = $u->get->execute(ContentKit::operator(), $first->item->id);
        self::assertSame('Third', $current->revision->title);
        self::assertSame(['summary' => 's'], $current->revision->fields);
        $old = $u->getRevision->execute(ContentKit::operator(), $first->item->id, 1);
        self::assertSame($first->revision->documentHash, $old->documentHash, 'An earlier revision is unchanged.');
        self::assertSame('A title', $old->title);
        self::assertSame(3, self::rows('cv_content_revision'));
    }

    #[Test]
    public function reviseWithAStaleVersionOrAMissingItemFails(): void
    {
        $first = self::create(ContentKit::createBody());
        $u = self::useCases();
        $body = $u->parser->parseRevision(['title' => 'X', 'document' => ContentKit::document()]);

        $codes = [];
        foreach ([[$first->item->id, 7], [Uuid::generate(), 0]] as [$id, $version]) {
            try {
                $u->revise->execute(ContentKit::operator(), $id, $version, $body);
            } catch (ContentException $e) {
                $codes[] = $e->contentCode;
            }
        }

        self::assertSame([ContentErrorCode::ItemStale, ContentErrorCode::ItemNotFound], $codes);
        self::assertSame(1, self::rows('cv_content_revision'));
    }

    #[Test]
    public function aFailedValidationOnReviseChangesNothing(): void
    {
        $first = self::create(ContentKit::createBody());
        $u = self::useCases();

        try {
            $u->revise->execute(ContentKit::operator(), $first->item->id, 0, $u->parser->parseRevision(['title' => 'X', 'fields' => ['summary' => str_repeat('x', 501)], 'document' => ContentKit::document()]));
            self::fail('A validation failure was expected.');
        } catch (ValidationFailedException) {
        }

        $read = $u->get->execute(ContentKit::operator(), $first->item->id);
        self::assertSame(0, $read->item->lockVersion);
        self::assertSame(1, $read->revision->number);
    }

    #[Test]
    public function reviseAnItemWhoseTypeWasRemovedIsReportedAsUnknownType(): void
    {
        $first = self::create(ContentKit::createBody());
        $u = self::useCases(types: new ContentTypeRegistry());

        try {
            $u->revise->execute(ContentKit::operator(), $first->item->id, 0, $u->parser->parseRevision(['title' => 'X', 'document' => ContentKit::document()]));
            self::fail('An error was expected.');
        } catch (ContentException $e) {
            self::assertSame(ContentErrorCode::TypeUnknown, $e->contentCode);
        }
        // The content is kept and still readable.
        self::assertSame('core/article', $u->get->execute(ContentKit::operator(), $first->item->id)->item->type);
    }

    #[Test]
    public function twoWritersWithTheSameLockVersionOneWinsAndOneIsStale(): void
    {
        $first = self::create(ContentKit::createBody());
        $id = $first->item->id;

        // The test process holds the row lock: it runs the guarded update in an open transaction.
        $holder = self::db()->connection();
        $holder->begin();
        $winner = Uuid::generate();
        $holder->execute('UPDATE cv_content_item SET lock_version = lock_version + 1, current_revision_id = :r WHERE id = :id AND lock_version = 0', ['id' => $id, 'r' => $winner]);
        $holder->execute(
            'INSERT INTO cv_content_revision (id, item_id, number, title, fields, document, document_hash) VALUES (:id, :item, 2, :t, CAST(:f AS jsonb), CAST(:d AS jsonb), :h)',
            ['id' => $winner, 'item' => $id, 't' => 'Winner', 'f' => '{}', 'd' => DocumentHasher::canonicalize(ContentKit::document()), 'h' => 'x'],
        );

        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/revise_peer.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            array_merge(getenv(), self::db()->env(), ['CHARTA_PEER_ITEM' => $id->toString(), 'CHARTA_PEER_LOCK' => '0']),
        );
        self::assertIsResource($process);
        stream_set_timeout($pipes[1], 30);

        try {
            self::waitUntilABackendWaitsForALock();
            $holder->commit();
            $line = trim((string) fgets($pipes[1]));
        } finally {
            if ($holder->inTransaction()) {
                $holder->rollBack();
            }
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }

        self::assertSame('content.item.stale', $line, 'The second writer waits for the row lock and then finds the version changed.');
        self::assertSame(2, self::rows('cv_content_revision'));
        $read = self::useCases()->get->execute(ContentKit::operator(), $id);
        self::assertSame(1, $read->item->lockVersion);
    }

    private static function waitUntilABackendWaitsForALock(): void
    {
        $c = self::db()->connection();
        for ($i = 0; $i < 300; ++$i) {
            $row = $c->fetchOne("SELECT count(*) AS n FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock'");
            if (($row['n'] ?? 0) > 0) {
                return;
            }
            usleep(50000);
        }
        self::fail('No backend waited for the row lock.');
    }

    #[Test]
    public function aRevisionSavedByTheUseCaseNeverIssuesAnUpdateOrDeleteOnRevisions(): void
    {
        $recording = new RecordingConnection(self::db()->connection());
        $u = self::useCases($recording);

        $view = $u->create->execute(ContentKit::operator(), $u->parser->parseCreate(ContentKit::createBody()));
        $u->revise->execute(ContentKit::operator(), $view->item->id, 0, $u->parser->parseRevision(['title' => 'Two', 'document' => ContentKit::document('two')]));
        $u->get->execute(ContentKit::operator(), $view->item->id);
        $u->listRevisions->execute(ContentKit::operator(), $view->item->id, PageRequest::of(null, null));
        $u->delete->execute(ContentKit::operator(), $view->item->id, 1);

        self::assertNotSame([], $recording->statements);
        foreach ($recording->statements as $sql) {
            self::assertDoesNotMatchRegularExpression('/\b(UPDATE|DELETE\s+FROM|TRUNCATE)\s+cv_content_revision\b/i', $sql);
        }
    }

    // ------------------------------------------------------------------ read

    #[Test]
    public function getAnUnknownItemIsNotFound(): void
    {
        $this->expectException(ContentException::class);
        $this->expectExceptionMessage('does not exist');
        self::useCases()->get->execute(ContentKit::operator(), Uuid::generate());
    }

    #[Test]
    public function listPagesWithAnOpaqueCursorUntilTheLastPage(): void
    {
        $ids = [];
        for ($i = 0; $i < 5; ++$i) {
            $ids[] = self::create(ContentKit::createBody())->item->id->toString();
        }
        sort($ids);
        $u = self::useCases();

        $seen = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $u->list->execute(ContentKit::operator(), PageRequest::of(2, $cursor));
            foreach ($page->items as $item) {
                $seen[] = $item->item->id->toString();
            }
            $cursor = $page->nextCursor;
            ++$pages;
        } while ($cursor !== null && $pages < 10);

        self::assertSame($ids, $seen);
        self::assertSame(3, $pages);
    }

    #[Test]
    public function listFiltersByTypeLocaleAndGroup(): void
    {
        $en = self::create(ContentKit::createBody(['type' => 'core/page']));
        self::create(ContentKit::createBody(['locale' => 'it', 'translationGroupId' => $en->item->translationGroupId->toString(), 'type' => 'core/page']));
        self::create(ContentKit::createBody());
        $u = self::useCases();

        self::assertCount(2, $u->list->execute(ContentKit::operator(), PageRequest::of(null, null), type: 'core/page')->items);
        self::assertCount(1, $u->list->execute(ContentKit::operator(), PageRequest::of(null, null), locale: 'it')->items);
        self::assertCount(2, $u->list->execute(ContentKit::operator(), PageRequest::of(null, null), translationGroupId: $en->item->translationGroupId)->items);
        self::assertSame([], $u->list->execute(ContentKit::operator(), PageRequest::of(null, null), type: 'core/page', locale: 'it', translationGroupId: Uuid::generate())->items);
    }

    #[Test]
    public function aBadCursorOrLimitIsRejected(): void
    {
        $u = self::useCases();
        $codes = [];
        foreach ([[0, null], [101, null], [null, '!!'], [null, 'bm90LWEtdXVpZA']] as [$limit, $cursor]) {
            try {
                $u->list->execute(ContentKit::operator(), PageRequest::of($limit, $cursor));
                $codes[] = 'none';
            } catch (ContentException $e) {
                $codes[] = $e->contentCode->value;
            }
        }

        self::assertSame(['content.pagination.invalid_limit', 'content.pagination.invalid_limit', 'content.pagination.invalid_cursor', 'content.pagination.invalid_cursor'], $codes);
    }

    #[Test]
    public function revisionsArePagedByNumberAndOneCanBeRead(): void
    {
        $first = self::create(ContentKit::createBody());
        $u = self::useCases();
        for ($i = 0; $i < 3; ++$i) {
            $u->revise->execute(ContentKit::operator(), $first->item->id, $i, $u->parser->parseRevision(['title' => 'R' . $i, 'document' => ContentKit::document()]));
        }

        $page1 = $u->listRevisions->execute(ContentKit::operator(), $first->item->id, PageRequest::of(3, null));
        self::assertSame([1, 2, 3], array_map(static fn($s): int => $s->number, $page1->items));
        self::assertNotNull($page1->nextCursor);
        $page2 = $u->listRevisions->execute(ContentKit::operator(), $first->item->id, PageRequest::of(3, $page1->nextCursor));
        self::assertSame([4], array_map(static fn($s): int => $s->number, $page2->items));
        self::assertNull($page2->nextCursor);

        self::assertSame('R1', $u->getRevision->execute(ContentKit::operator(), $first->item->id, 3)->title);
        foreach ([[Uuid::generate(), 1, ContentErrorCode::ItemNotFound], [$first->item->id, 99, ContentErrorCode::RevisionNotFound]] as [$id, $number, $code]) {
            try {
                $u->getRevision->execute(ContentKit::operator(), $id, $number);
                self::fail('An error was expected.');
            } catch (ContentException $e) {
                self::assertSame($code, $e->contentCode);
            }
        }
        try {
            $u->listRevisions->execute(ContentKit::operator(), Uuid::generate(), PageRequest::of(null, null));
            self::fail('An error was expected.');
        } catch (ContentException $e) {
            self::assertSame(ContentErrorCode::ItemNotFound, $e->contentCode);
        }
    }

    // ---------------------------------------------------------------- delete

    #[Test]
    public function deleteNeedsTheCurrentLockVersionAndRemovesTheRevisions(): void
    {
        $first = self::create(ContentKit::createBody());
        $u = self::useCases();
        $u->revise->execute(ContentKit::operator(), $first->item->id, 0, $u->parser->parseRevision(['title' => 'Two', 'document' => ContentKit::document()]));

        try {
            $u->delete->execute(ContentKit::operator(), $first->item->id, 0);
            self::fail('A stale error was expected.');
        } catch (ContentException $e) {
            self::assertSame(ContentErrorCode::ItemStale, $e->contentCode);
        }
        self::assertSame(2, self::rows('cv_content_revision'));

        $u->delete->execute(ContentKit::operator(), $first->item->id, 1);

        self::assertSame(0, self::rows('cv_content_item'));
        self::assertSame(0, self::rows('cv_content_revision'));
        self::assertSame(0, self::rows('cv_content_translation_group'));
        try {
            $u->delete->execute(ContentKit::operator(), $first->item->id, 1);
            self::fail('A not-found error was expected.');
        } catch (ContentException $e) {
            self::assertSame(ContentErrorCode::ItemNotFound, $e->contentCode);
        }
    }

    #[Test]
    public function listContentTypesNeedsNoDatabaseRows(): void
    {
        $ids = array_map(static fn($t): string => $t->id, self::useCases()->listTypes->execute(ContentKit::operator()));

        self::assertSame(['core/article', 'core/page'], $ids);
    }
}
