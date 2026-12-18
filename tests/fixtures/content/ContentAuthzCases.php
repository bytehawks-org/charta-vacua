<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Content;

use ChartaVacua\Content\Application\ContentUseCases;
use ChartaVacua\Content\Application\ContentView;
use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Content\Domain\Content\ItemState;
use ChartaVacua\Content\Domain\Content\RevisionKind;
use ChartaVacua\Content\Domain\Pagination\PageRequest;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Auth\PrincipalKind;
use ChartaVacua\Identity\Authz\AccessDenied;
use ChartaVacua\Identity\Domain\User\UserId;
use ChartaVacua\Tests\Fixtures\Database\AuditSchemaAssertion;
use ChartaVacua\Tests\Fixtures\Identity\IdentityKit;
use ChartaVacua\Tests\Fixtures\Kernel\FixedClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ContentDatabase.php';
require_once __DIR__ . '/ContentKit.php';
require_once __DIR__ . '/../identity/IdentityKit.php';
require_once __DIR__ . '/../kernel/Support.php';
require_once __DIR__ . '/../database/AuditSchemaAssertion.php';

/**
 * Authorization, read rules, publishing and audit of the content use cases (ADR-026, ADR-027) with the real RBAC
 * authorizer and the built-in roles, on a real engine. Concrete classes name the engine.
 */
abstract class ContentAuthzCases extends TestCase
{
    private static ?ContentDatabase $db = null;

    /** @var array<string, Principal> */
    private array $principals = [];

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
        $this->principals = [];
    }

    private static function db(): ContentDatabase
    {
        return self::$db ?? throw new \LogicException('No database.');
    }

    private static function useCases(): ContentUseCases
    {
        return ContentKit::useCases(self::db()->connection());
    }

    /** A stored user with one built-in role (or none), as a session principal. */
    private function as(string $key, ?string $role): Principal
    {
        if (isset($this->principals[$key])) {
            return $this->principals[$key];
        }
        $c = self::db()->connection();
        $name = 'user-' . $key;
        IdentityKit::useCases($c, new FixedClock())->createUser->execute($name, null, ucfirst($name), 'correct horse battery staple');
        if ($role !== null) {
            $c->execute('INSERT INTO cv_identity_user_role (user_id, role_key) SELECT id, :role FROM cv_identity_user WHERE username = :name', ['role' => $role, 'name' => $name]);
        }
        $row = $c->fetchOne('SELECT id FROM cv_identity_user WHERE username = :name', ['name' => $name]);
        self::assertNotNull($row);
        $id = UserId::tryFromString((string) $row['id']);
        self::assertNotNull($id);

        return $this->principals[$key] = new Principal(PrincipalKind::User, $id, $name, ucfirst($name), 'session-' . $name, new \DateTimeImmutable(), true, 'csrf');
    }

    private function create(Principal $actor, string $slug = ''): ContentView
    {
        $u = self::useCases();

        return $u->create->execute($actor, $u->parser->parseCreate(ContentKit::createBody($slug === '' ? [] : ['slug' => $slug])));
    }

    private function revise(Principal $actor, ContentView $view, string $text = 'next'): ContentView
    {
        $u = self::useCases();

        return $u->revise->execute($actor, $view->item->id, $view->item->lockVersion, $u->parser->parseRevision(['title' => $text, 'document' => ContentKit::document($text)]));
    }

    /** @return array<string, mixed> */
    private static function auditRow(string $action, ?string $outcome = null): array
    {
        $rows = self::db()->connection()->fetchAll(
            'SELECT * FROM cv_content_audit WHERE action = :a' . ($outcome === null ? '' : ' AND outcome = :o') . ' ORDER BY occurred_at, id',
            ['a' => $action] + ($outcome === null ? [] : ['o' => $outcome]),
        );
        self::assertCount(1, $rows, $action);

        return $rows[0];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<array-key, mixed>
     */
    private static function details(array $row): array
    {
        $decoded = json_decode(is_string($row['details'] ?? null) ? $row['details'] : '', true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private static function auditCount(): int
    {
        return (int) (self::db()->connection()->fetchOne('SELECT count(*) AS n FROM cv_content_audit')['n'] ?? -1);
    }

    private static function assertCode(ContentErrorCode $code, \Closure $work): void
    {
        try {
            $work();
        } catch (ContentException $e) {
            self::assertSame($code, $e->contentCode);

            return;
        }
        self::fail('Expected ' . $code->value);
    }

    private static function assertDenied(string $permission, \Closure $work): void
    {
        try {
            $work();
        } catch (AccessDenied $e) {
            self::assertSame($permission, $e->permission);

            return;
        }
        self::fail('Expected a denial of ' . $permission);
    }

    // ---------------------------------------------------------------- state and publishing

    #[Test]
    public function theStateIsDraftThenPublishedThenPublishedWithChangesThenDraftAgain(): void
    {
        $editor = $this->as('ed', 'editor');
        $u = self::useCases();
        $draft = $this->create($editor);
        self::assertSame(ItemState::Draft, $draft->item->state());

        $published = $u->publish->execute($editor, $draft->item->id, $draft->item->lockVersion);
        self::assertSame(ItemState::Published, $published->item->state());
        self::assertSame(1, $published->item->lockVersion - $draft->item->lockVersion);
        self::assertNotNull($published->item->publishedAt);
        self::assertNotNull($published->item->firstPublishedAt);
        self::assertTrue($published->item->publishedBy?->equals($editor->userId->uuid));

        $changed = $this->revise($editor, $published);
        self::assertSame(ItemState::PublishedWithChanges, $changed->item->state());

        $unpublished = $u->unpublish->execute($editor, $draft->item->id, $changed->item->lockVersion);
        self::assertSame(ItemState::Draft, $unpublished->item->state());
        self::assertNull($unpublished->item->publishedAt);
        self::assertNull($unpublished->item->publishedBy);
        self::assertEquals($published->item->firstPublishedAt, $unpublished->item->firstPublishedAt, 'The first publication time is never cleared.');
    }

    #[Test]
    public function anOlderRevisionCanBePublishedAndTheCurrentOneStaysADraft(): void
    {
        $editor = $this->as('ed', 'editor');
        $u = self::useCases();
        $one = $this->create($editor);
        $two = $this->revise($editor, $one, 'two');

        $published = $u->publish->execute($editor, $one->item->id, $two->item->lockVersion, 1);

        self::assertSame(ItemState::PublishedWithChanges, $published->item->state());
        self::assertSame(2, $published->revision->number, 'The result shows the current revision.');
        self::assertTrue($published->item->publishedRevisionId?->equals($one->revision->id));
    }

    #[Test]
    public function publishAndUnpublishNeedTheCurrentLockVersion(): void
    {
        $editor = $this->as('ed', 'editor');
        $u = self::useCases();
        $item = $this->create($editor);
        $this->revise($editor, $item);

        self::assertCode(ContentErrorCode::ItemStale, fn() => $u->publish->execute($editor, $item->item->id, 0));
        self::assertSame(ItemState::Draft, $u->get->execute($editor, $item->item->id)->item->state());

        $fresh = $u->get->execute($editor, $item->item->id);
        $published = $u->publish->execute($editor, $item->item->id, $fresh->item->lockVersion);
        self::assertCode(ContentErrorCode::ItemStale, fn() => $u->unpublish->execute($editor, $item->item->id, $fresh->item->lockVersion));
        $u->unpublish->execute($editor, $item->item->id, $published->item->lockVersion);
    }

    #[Test]
    public function aPublishRacingWithARevisionLeavesExactlyOneWinner(): void
    {
        $editor = $this->as('ed', 'editor');
        $u = self::useCases();
        $item = $this->create($editor);

        // Both callers read lock version 0; the revision wins, the publish is stale.
        $this->revise($editor, $item);
        self::assertCode(ContentErrorCode::ItemStale, fn() => $u->publish->execute($editor, $item->item->id, 0));
        self::assertNull($u->get->execute($editor, $item->item->id)->item->publishedRevisionId);
    }

    #[Test]
    public function aRevisionOfAnotherItemOrAMissingNumberIsRefused(): void
    {
        $editor = $this->as('ed', 'editor');
        $u = self::useCases();
        $a = $this->create($editor);
        $b = $this->create($editor);

        self::assertCode(ContentErrorCode::PublishInvalidRevision, fn() => $u->publish->execute($editor, $a->item->id, 0, 7));
        self::assertCode(ContentErrorCode::PublishInvalidRevision, fn() => $u->publish->execute($editor, $a->item->id, 0, 0));
        self::assertSame(1, $b->revision->number);
        self::assertSame(0, $u->get->execute($editor, $a->item->id)->item->lockVersion, 'A refused publish changes nothing.');
    }

    #[Test]
    public function unpublishingADraftIsAConflict(): void
    {
        $editor = $this->as('ed', 'editor');
        $item = $this->create($editor);

        self::assertCode(ContentErrorCode::PublishNotPublished, fn() => self::useCases()->unpublish->execute($editor, $item->item->id, 0));
    }

    #[Test]
    public function publishingAMissingItemIsNotFound(): void
    {
        self::assertCode(ContentErrorCode::ItemNotFound, fn() => self::useCases()->publish->execute($this->as('ed', 'editor'), Uuid::generate(), 0));
    }

    // ---------------------------------------------------------------- permissions and _own

    #[Test]
    public function aUserWithoutTheCreatePermissionIsDenied(): void
    {
        self::assertDenied('content.item.create', fn() => $this->create($this->as('rd', 'reader')));
        self::assertDenied('content.item.create', fn() => $this->create($this->as('nobody', null)));
        self::assertSame(2, self::auditCount(), 'Both denials are audited.');
    }

    #[Test]
    public function theOwnerIsTheAuthorOfTheFirstRevision(): void
    {
        $author = $this->as('au', 'author');
        $item = $this->create($author);

        self::assertTrue($item->item->ownerId?->equals($author->userId->uuid));
        self::assertTrue($item->revision->authorId?->equals($author->userId->uuid));
        $revised = $this->revise($this->as('ed', 'editor'), $item);
        self::assertTrue($revised->item->ownerId?->equals($author->userId->uuid), 'A later revision by an editor does not change the owner.');
    }

    #[Test]
    public function anAuthorChangesAndDeletesOnlyOwnItems(): void
    {
        $alice = $this->as('alice', 'author');
        $bob = $this->as('bob', 'author');
        $u = self::useCases();
        $own = $this->create($alice);
        $foreign = $this->create($bob);

        $this->revise($alice, $own);
        // Another author's draft is invisible to Alice: the answer is the same as for a missing item.
        self::assertCode(ContentErrorCode::ItemNotFound, fn() => $this->revise($alice, $foreign));
        self::assertCode(ContentErrorCode::ItemNotFound, fn() => $u->delete->execute($alice, $foreign->item->id, 0));
        $u->delete->execute($alice, $own->item->id, 1);
        self::assertCode(ContentErrorCode::ItemNotFound, fn() => $u->get->execute($alice, $own->item->id));
    }

    #[Test]
    public function anAuthorCannotChangeAPublishedItemOfAnotherUserWithoutTheBasePermission(): void
    {
        $alice = $this->as('alice', 'author');
        $bob = $this->as('bob', 'author');
        $editor = $this->as('ed', 'editor');
        $u = self::useCases();
        $item = $this->create($bob);
        $u->publish->execute($editor, $item->item->id, 0);

        // Alice reads the published item, but update_own does not cover it.
        self::assertSame(ItemState::Published, $u->get->execute($alice, $item->item->id)->item->state());
        self::assertDenied('content.item.update', fn() => $this->revise($alice, $u->get->execute($editor, $item->item->id)));
    }

    #[Test]
    public function deleteOwnIsRefusedOnceTheItemWasPublishedEvenAfterAnUnpublish(): void
    {
        $author = $this->as('au', 'author');
        $editor = $this->as('ed', 'editor');
        $u = self::useCases();
        $item = $this->create($author);
        $published = $u->publish->execute($editor, $item->item->id, 0);
        self::assertDenied('content.item.delete', fn() => $u->delete->execute($author, $item->item->id, $published->item->lockVersion));

        $draft = $u->unpublish->execute($editor, $item->item->id, $published->item->lockVersion);
        self::assertDenied('content.item.delete', fn() => $u->delete->execute($author, $item->item->id, $draft->item->lockVersion));

        $u->delete->execute($editor, $item->item->id, $draft->item->lockVersion);
    }

    #[Test]
    public function onlyAPublisherMayPublishAndUnpublish(): void
    {
        $author = $this->as('au', 'author');
        $reader = $this->as('rd', 'reader');
        $u = self::useCases();
        $item = $this->create($author);
        $live = $this->create($this->as('ed', 'editor'));
        $published = $u->publish->execute($this->as('ed', 'editor'), $live->item->id, 0);

        self::assertDenied('content.item.publish', fn() => $u->publish->execute($author, $item->item->id, 0));
        self::assertDenied('content.item.publish', fn() => $u->unpublish->execute($reader, $live->item->id, $published->item->lockVersion));
    }

    // ---------------------------------------------------------------- read rules

    #[Test]
    public function aReaderSeesPublishedItemsOnlyAndADraftLooksMissing(): void
    {
        $editor = $this->as('ed', 'editor');
        $reader = $this->as('rd', 'reader');
        $u = self::useCases();
        $draft = $this->create($editor);
        $live = $this->create($editor);
        $u->publish->execute($editor, $live->item->id, 0);
        $changed = $this->revise($editor, $u->get->execute($editor, $live->item->id), 'newer');

        self::assertCode(ContentErrorCode::ItemNotFound, fn() => $u->get->execute($reader, $draft->item->id));
        $seen = $u->get->execute($reader, $live->item->id);
        self::assertSame(RevisionKind::Published, $seen->kind);
        self::assertSame(1, $seen->revision->number, 'A reader sees the published revision, not the newer draft.');
        self::assertFalse($seen->draftVisible());
        self::assertSame(2, $changed->revision->number);
        self::assertSame(2, $u->get->execute($editor, $live->item->id)->revision->number);
    }

    #[Test]
    public function anAuthorSeesPublishedItemsAndOwnDrafts(): void
    {
        $alice = $this->as('alice', 'author');
        $bob = $this->as('bob', 'author');
        $editor = $this->as('ed', 'editor');
        $u = self::useCases();
        $ownDraft = $this->create($alice);
        $foreignDraft = $this->create($bob);
        $foreignLive = $this->create($bob);
        $u->publish->execute($editor, $foreignLive->item->id, 0);

        self::assertSame(RevisionKind::Current, $u->get->execute($alice, $ownDraft->item->id)->kind);
        self::assertCode(ContentErrorCode::ItemNotFound, fn() => $u->get->execute($alice, $foreignDraft->item->id));
        self::assertSame(RevisionKind::Published, $u->get->execute($alice, $foreignLive->item->id)->kind);
    }

    #[Test]
    public function aListIsFilteredInSqlSoPagesAreNeverShort(): void
    {
        $editor = $this->as('ed', 'editor');
        $reader = $this->as('rd', 'reader');
        $u = self::useCases();
        $published = [];
        for ($i = 0; $i < 6; ++$i) {
            $view = $this->create($editor);
            // Every second item stays a draft, so a filter applied after paging would leave short pages.
            if ($i % 2 === 0) {
                $u->publish->execute($editor, $view->item->id, 0);
                $published[] = $view->item->id->toString();
            }
        }
        sort($published);

        $seen = [];
        $cursor = null;
        $sizes = [];
        do {
            $page = $u->list->execute($reader, PageRequest::of(2, $cursor));
            $sizes[] = count($page->items);
            foreach ($page->items as $listed) {
                $seen[] = $listed->item->id->toString();
                self::assertFalse($listed->draftVisible);
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null && count($sizes) < 10);

        self::assertSame($published, $seen);
        self::assertSame([2, 1], $sizes);
    }

    #[Test]
    public function theSqlFilterAndTheScopeRuleAgree(): void
    {
        $editor = $this->as('ed', 'editor');
        $alice = $this->as('alice', 'author');
        $bob = $this->as('bob', 'author');
        $u = self::useCases();
        $items = [
            $this->create($alice), $this->create($alice), $this->create($bob), $this->create($bob), $this->create($editor),
        ];
        $u->publish->execute($editor, $items[1]->item->id, 0);
        $u->publish->execute($editor, $items[2]->item->id, 0);
        $everything = array_map(static fn(ContentView $v) => $u->get->execute(ContentKit::operator(), $v->item->id)->item, $items);

        foreach ([$editor, $alice, $bob, $this->as('rd', 'reader'), $this->as('nobody', null)] as $principal) {
            $scope = $u->access->scopeFor($principal);
            $expected = [];
            foreach ($everything as $item) {
                if ($scope->sees($item)) {
                    $expected[] = $item->id->toString();
                }
            }
            sort($expected);
            $actual = array_map(static fn($listed): string => $listed->item->id->toString(), $u->list->execute($principal, PageRequest::of(100, null))->items);
            sort($actual);

            self::assertSame($expected, $actual, $principal->username);
        }
    }

    #[Test]
    public function aUserWithoutAnyReadPermissionGetsAnEmptyListAndADenial(): void
    {
        $nobody = $this->as('nobody', null);
        $this->create($this->as('ed', 'editor'));
        $u = self::useCases();

        self::assertSame([], $u->list->execute($nobody, PageRequest::of(null, null))->items);
        self::assertDenied('content.item.read', fn() => $u->listTypes->execute($nobody));
    }

    #[Test]
    public function previewAndRevisionEndpointsAreDraftReads(): void
    {
        $editor = $this->as('ed', 'editor');
        $reader = $this->as('rd', 'reader');
        $author = $this->as('au', 'author');
        $u = self::useCases();
        $item = $this->create($author);
        $live = $this->create($editor);
        $u->publish->execute($editor, $live->item->id, 0);

        // Draft endpoints answer 404 to a principal that may not read drafts, even for a published item.
        self::assertCode(ContentErrorCode::ItemNotFound, fn() => $u->preview->execute($reader, $item->item->id));
        self::assertCode(ContentErrorCode::ItemNotFound, fn() => $u->preview->execute($reader, $live->item->id));
        self::assertCode(ContentErrorCode::ItemNotFound, fn() => $u->listRevisions->execute($reader, $live->item->id, PageRequest::of(null, null)));
        self::assertCode(ContentErrorCode::ItemNotFound, fn() => $u->getRevision->execute($reader, $live->item->id, 1));
        // The owner reads the own draft; an editor reads every draft.
        self::assertSame(RevisionKind::Current, $u->preview->execute($author, $item->item->id)->kind);
        self::assertCount(1, $u->listRevisions->execute($editor, $item->item->id, PageRequest::of(null, null))->items);
    }

    #[Test]
    public function aPreviewNamesTheKindOfTheRevision(): void
    {
        $editor = $this->as('ed', 'editor');
        $u = self::useCases();
        $one = $this->create($editor);
        $published = $u->publish->execute($editor, $one->item->id, 0);
        $this->revise($editor, $published, 'two');
        $this->revise($editor, $u->get->execute($editor, $one->item->id), 'three');

        self::assertSame(RevisionKind::Current, $u->preview->execute($editor, $one->item->id)->kind);
        self::assertSame(RevisionKind::Published, $u->preview->execute($editor, $one->item->id, 1)->kind);
        self::assertSame(RevisionKind::Historic, $u->preview->execute($editor, $one->item->id, 2)->kind);
        self::assertCode(ContentErrorCode::RevisionNotFound, fn() => $u->preview->execute($editor, $one->item->id, 9));
    }

    // ---------------------------------------------------------------- audit

    #[Test]
    public function everyWriteAppendsOneSuccessRowInItsTransaction(): void
    {
        $editor = $this->as('ed', 'editor');
        $u = self::useCases();
        $item = $this->create($editor);
        $revised = $this->revise($editor, $item);
        $published = $u->publish->execute($editor, $item->item->id, $revised->item->lockVersion);
        $draft = $u->unpublish->execute($editor, $item->item->id, $published->item->lockVersion);
        $u->delete->execute($editor, $item->item->id, $draft->item->lockVersion);

        foreach (['content.item.create', 'content.item.revise', 'content.item.publish', 'content.item.unpublish', 'content.item.delete'] as $action) {
            $row = self::auditRow($action);
            self::assertSame('success', $row['outcome']);
            self::assertSame($editor->userId->toString(), $row['actor_id']);
            self::assertSame('user', $row['actor_kind']);
            self::assertSame($item->item->id->toString(), $row['resource_id']);
            self::assertSame('content', $row['resource_type']);
        }
        self::assertSame(['revision' => 2], self::details(self::auditRow('content.item.publish')));
    }

    #[Test]
    public function aFailedWriteLeavesNoSuccessRow(): void
    {
        $editor = $this->as('ed', 'editor');
        $item = $this->create($editor);
        $before = self::auditCount();

        self::assertCode(ContentErrorCode::ItemStale, fn() => self::useCases()->publish->execute($editor, $item->item->id, 5));
        self::assertCode(ContentErrorCode::PublishInvalidRevision, fn() => self::useCases()->publish->execute($editor, $item->item->id, 0, 4));

        self::assertSame($before, self::auditCount());
    }

    #[Test]
    public function aDenialIsAuditedAndAHiddenItemIsMarked(): void
    {
        $reader = $this->as('rd', 'reader');
        $author = $this->as('au', 'author');
        $editor = $this->as('ed', 'editor');
        $item = $this->create($editor);
        $u = self::useCases();
        $u->publish->execute($editor, $item->item->id, 0);
        $draft = $this->create($author);

        self::assertDenied('content.item.publish', fn() => $u->unpublish->execute($reader, $item->item->id, 1));
        $denial = self::auditRow('content.item.publish', 'denied');
        self::assertSame($reader->userId->toString(), $denial['actor_id']);
        self::assertSame($item->item->id->toString(), $denial['resource_id']);
        self::assertArrayHasKey('reason', self::details($denial));

        self::assertCode(ContentErrorCode::ItemNotFound, fn() => $u->get->execute($reader, $draft->item->id));
        $hidden = self::auditRow('content.item.read', 'denied');
        self::assertTrue(self::details($hidden)['hidden'] ?? false);
    }

    #[Test]
    public function theOperatorIsStoredAsNullNeverAsTheNilUuid(): void
    {
        $operator = ContentKit::operator();
        $u = self::useCases();
        $item = $u->create->execute($operator, $u->parser->parseCreate(ContentKit::createBody()));
        $published = $u->publish->execute($operator, $item->item->id, 0);

        self::assertNull($item->item->ownerId);
        self::assertNull($item->revision->authorId);
        self::assertNull($published->item->publishedBy);
        $row = self::db()->connection()->fetchOne('SELECT published_by FROM cv_content_item WHERE id = :id', ['id' => $item->item->id->toString()]);
        self::assertNotNull($row);
        self::assertNull($row['published_by']);
        $rows = self::db()->connection()->fetchAll('SELECT actor_id, actor_kind FROM cv_content_audit');
        self::assertNotSame([], $rows);
        foreach ($rows as $audit) {
            self::assertNull($audit['actor_id']);
            self::assertSame('cli', $audit['actor_kind']);
        }
        self::assertSame(0, (int) (self::db()->connection()->fetchOne("SELECT count(*) AS n FROM cv_content_revision WHERE author_id = '00000000-0000-0000-0000-000000000000'")['n'] ?? -1));
    }

    #[Test]
    public function theAuditTableFollowsTheCommonSchema(): void
    {
        AuditSchemaAssertion::assertConforms(self::db()->connection(), 'cv_content_audit');
    }
}
