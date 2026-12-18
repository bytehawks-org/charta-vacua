<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity\Audit;

use ChartaVacua\Database\Audit\AuditActorKind;
use ChartaVacua\Database\Audit\AuditCursor;
use ChartaVacua\Database\Audit\AuditEntry;
use ChartaVacua\Database\Audit\AuditOutcome;
use ChartaVacua\Database\Audit\AuditQuery;
use ChartaVacua\Database\Audit\AuditSource;
use ChartaVacua\Database\Audit\AuditSourceRegistry;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Audit\AuditFilter;
use ChartaVacua\Identity\Audit\AuditQueryService;
use ChartaVacua\Identity\Audit\AuditRecorder;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Auth\PrincipalKind;
use ChartaVacua\Identity\Authz\AccessDenied;
use ChartaVacua\Identity\Authz\Authorizer;
use ChartaVacua\Identity\Authz\Decision;
use ChartaVacua\Identity\Authz\DecisionReason;
use ChartaVacua\Identity\Authz\ResourceRef;
use ChartaVacua\Identity\Domain\User\UserId;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Tests\Fixtures\Database\RecordingConnection;
use ChartaVacua\Tests\Fixtures\Kernel\FixedClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../fixtures/database/RecordingConnection.php';
require_once __DIR__ . '/../../../fixtures/kernel/Support.php';

/** An in-memory source that applies the cursor and the limit like a table source. */
final class ListAuditSource implements AuditSource
{
    /** @var list<AuditQuery> */
    public array $queries = [];

    /** @param list<AuditEntry> $entries */
    public function __construct(private readonly string $owner, private readonly array $entries) {}

    public function owner(): string
    {
        return $this->owner;
    }

    public function page(AuditQuery $q): array
    {
        $this->queries[] = $q;
        $entries = $this->entries;
        usort($entries, static fn(AuditEntry $a, AuditEntry $b): int => [$b->occurredAt, $b->id->toString()] <=> [$a->occurredAt, $a->id->toString()]);
        if ($q->cursor !== null) {
            $cursor = $q->cursor;
            $entries = array_values(array_filter($entries, static fn(AuditEntry $e): bool => [$e->occurredAt, $e->id->toString()] < [$cursor->occurredAt, $cursor->id->toString()]));
        }
        if ($q->action !== null) {
            $action = $q->action;
            $entries = array_values(array_filter($entries, static fn(AuditEntry $e): bool => $e->action === $action));
        }

        return array_slice($entries, 0, $q->limit);
    }
}

/** Allows or denies `identity.audit.read`. */
final class StubAuthorizer implements Authorizer
{
    public function __construct(private readonly bool $allow) {}

    public function decide(Principal $principal, string $permission, ?ResourceRef $resource = null): Decision
    {
        return new Decision($this->allow, $this->allow ? DecisionReason::Granted : DecisionReason::NotGranted);
    }

    public function authorize(Principal $principal, string $permission, ?ResourceRef $resource = null): void
    {
        if (!$this->allow) {
            throw new AccessDenied($permission, DecisionReason::NotGranted);
        }
    }
}

#[CoversClass(AuditQueryService::class)]
#[CoversClass(AuditFilter::class)]
final class AuditQueryServiceTest extends TestCase
{
    private const string BASE = '2026-12-18T10:00:00';

    private static function entry(int $second, string $action = 'identity.auth.login', ?string $idPrefix = null): AuditEntry
    {
        $id = $idPrefix === null ? Uuid::generate() : Uuid::parse($idPrefix . '-0000-7000-8000-000000000000');

        return new AuditEntry($id, new \DateTimeImmutable(self::BASE . sprintf('.%06d+00:00', $second)), null, AuditActorKind::Cli, $action, null, null, AuditOutcome::Success, null);
    }

    private static function principal(): Principal
    {
        return new Principal(PrincipalKind::User, UserId::generate(), 'admin', 'Admin', 'session', new \DateTimeImmutable(), true, 'csrf');
    }

    private static function service(bool $allow, AuditSource ...$sources): AuditQueryService
    {
        return new AuditQueryService(
            AuditSourceRegistry::of(array_values($sources)),
            new StubAuthorizer($allow),
            new AuditRecorder(new TransactionManager(self::$recorded = new RecordingConnection()), new FixedClock(), static fn(): string => 'corr-9'),
        );
    }

    private static ?RecordingConnection $recorded = null;

    /**
     * @param list<array{owner: string, entry: AuditEntry}> $items
     *
     * @return list<string>
     */
    private static function ids(array $items): array
    {
        return array_map(static fn(array $item): string => $item['entry']->id->toString(), $items);
    }

    #[Test]
    public function twoSourcesAreMergedNewestFirstWithTiesBrokenByDescendingId(): void
    {
        $a = new ListAuditSource('charta/identity', [self::entry(1, idPrefix: '00000001'), self::entry(5, idPrefix: '00000005'), self::entry(3, idPrefix: '0000000a')]);
        $b = new ListAuditSource('charta/content', [self::entry(3, idPrefix: '0000000b'), self::entry(2, idPrefix: '00000002'), self::entry(5, idPrefix: '00000006')]);

        $page = self::service(true, $a, $b)->list(self::principal(), new AuditFilter());

        self::assertSame([
            '00000006-0000-7000-8000-000000000000',
            '00000005-0000-7000-8000-000000000000',
            '0000000b-0000-7000-8000-000000000000',
            '0000000a-0000-7000-8000-000000000000',
            '00000002-0000-7000-8000-000000000000',
            '00000001-0000-7000-8000-000000000000',
        ], self::ids($page->items));
        self::assertSame(['charta/content', 'charta/identity', 'charta/content', 'charta/identity', 'charta/content', 'charta/identity'], array_column($page->items, 'owner'));
        self::assertNull($page->nextCursor);
    }

    #[Test]
    public function pagingWithTheCursorVisitsEveryEntryOnceAcrossOwners(): void
    {
        $identity = [];
        $content = [];
        for ($i = 1; $i <= 7; ++$i) {
            // Pairs of entries share one instant, one in each owner, so ties cross the page boundary.
            $identity[] = self::entry(intdiv($i, 2), idPrefix: sprintf('%08x', $i * 2));
            $content[] = self::entry(intdiv($i, 2), idPrefix: sprintf('%08x', $i * 2 + 1));
        }
        $service = self::service(true, new ListAuditSource('charta/identity', $identity), new ListAuditSource('charta/content', $content));

        $seen = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $service->list(self::principal(), new AuditFilter(limit: 3, cursor: $cursor));
            self::assertLessThanOrEqual(3, count($page->items));
            array_push($seen, ...self::ids($page->items));
            $cursor = $page->nextCursor;
            ++$pages;
        } while ($cursor !== null && $pages < 10);

        $expected = array_map(static fn(AuditEntry $e): string => $e->id->toString(), [...$identity, ...$content]);
        self::assertCount(14, $seen);
        self::assertSame(14, count(array_unique($seen)));
        self::assertEqualsCanonicalizing($expected, $seen);
        self::assertSame(5, $pages);
        $order = $seen;
        $sorted = $seen;
        usort($sorted, static function (string $x, string $y) use ($identity, $content): int {
            $find = static function (string $id) use ($identity, $content): AuditEntry {
                foreach ([...$identity, ...$content] as $entry) {
                    if ($entry->id->toString() === $id) {
                        return $entry;
                    }
                }
                throw new \LogicException('Unknown id.');
            };
            $a = $find($x);
            $b = $find($y);

            return [$b->occurredAt, $b->id->toString()] <=> [$a->occurredAt, $a->id->toString()];
        });
        self::assertSame($sorted, $order);
    }

    #[Test]
    public function everySourceGetsTheSameFiltersAndLimitPlusOne(): void
    {
        $a = new ListAuditSource('charta/identity', []);
        $b = new ListAuditSource('charta/content', []);
        $actor = Uuid::generate();

        self::service(true, $a, $b)->list(self::principal(), new AuditFilter(actorId: $actor, resourceType: 'user', resourceId: 'x', action: 'identity.auth.login', limit: 20));

        foreach ([$a, $b] as $source) {
            self::assertCount(1, $source->queries);
            self::assertSame(21, $source->queries[0]->limit);
            self::assertSame($actor, $source->queries[0]->actorId);
            self::assertSame('user', $source->queries[0]->resourceType);
            self::assertSame('x', $source->queries[0]->resourceId);
            self::assertSame('identity.auth.login', $source->queries[0]->action);
        }
    }

    #[Test]
    public function theOwnerFilterReadsOnlyThatSource(): void
    {
        $a = new ListAuditSource('charta/identity', [self::entry(1)]);
        $b = new ListAuditSource('charta/content', [self::entry(2)]);

        $page = self::service(true, $a, $b)->list(self::principal(), new AuditFilter(owner: 'charta/content'));

        self::assertSame([], $a->queries);
        self::assertSame(['charta/content'], array_column($page->items, 'owner'));
    }

    /**
     * @return iterable<string, array{AuditFilter, IdentityErrorCode}>
     */
    public static function badFilters(): iterable
    {
        yield 'limit zero' => [new AuditFilter(limit: 0), IdentityErrorCode::AuditInvalidLimit];
        yield 'limit over max' => [new AuditFilter(limit: 201), IdentityErrorCode::AuditInvalidLimit];
        yield 'garbage cursor' => [new AuditFilter(cursor: 'garbage!'), IdentityErrorCode::AuditInvalidCursor];
        yield 'forged cursor' => [new AuditFilter(cursor: rtrim(strtr(base64_encode('{"t":"x","i":"y"}'), '+/', '-_'), '=')), IdentityErrorCode::AuditInvalidCursor];
        yield 'resource id alone' => [new AuditFilter(resourceId: 'x'), IdentityErrorCode::AuditInvalidFilter];
        yield 'unknown owner' => [new AuditFilter(owner: 'charta/missing'), IdentityErrorCode::AuditInvalidFilter];
        yield 'inverted range' => [new AuditFilter(from: new \DateTimeImmutable('2026-12-02T00:00:00+00:00'), to: new \DateTimeImmutable('2026-12-01T00:00:00+00:00')), IdentityErrorCode::AuditInvalidFilter];
    }

    #[Test]
    #[DataProvider('badFilters')]
    public function anInvalidFilterIsRefusedBeforeAnySourceIsRead(AuditFilter $filter, IdentityErrorCode $code): void
    {
        $source = new ListAuditSource('charta/identity', []);

        try {
            self::service(true, $source)->list(self::principal(), $filter);
            self::fail('Expected a refusal.');
        } catch (IdentityException $e) {
            self::assertSame($code, $e->identityCode);
            self::assertSame([], $source->queries);
        }
    }

    #[Test]
    public function theLimitBoundsAreAccepted(): void
    {
        $source = new ListAuditSource('charta/identity', []);
        $service = self::service(true, $source);

        $service->list(self::principal(), new AuditFilter(limit: 1));
        $service->list(self::principal(), new AuditFilter(limit: 200));
        $service->list(self::principal(), new AuditFilter());

        self::assertSame([2, 201, 51], array_map(static fn(AuditQuery $q): int => $q->limit, $source->queries));
    }

    #[Test]
    public function aCallerWithoutThePermissionIsDeniedReadsNothingAndTheDenialIsRecorded(): void
    {
        $source = new ListAuditSource('charta/identity', [self::entry(1)]);
        $service = self::service(false, $source);

        try {
            $service->list(self::principal(), new AuditFilter());
            self::fail('Expected a denial.');
        } catch (AccessDenied $e) {
            self::assertSame('identity.audit.read', $e->permission);
        }

        self::assertSame([], $source->queries);
        $statements = self::$recorded->statements ?? [];
        self::assertCount(1, $statements);
        self::assertStringContainsString('INSERT INTO "cv_identity_audit"', $statements[0]['sql']);
        self::assertSame('denied', $statements[0]['params']['outcome']);
        self::assertSame('identity.audit.read', $statements[0]['params']['action']);
        self::assertSame('corr-9', $statements[0]['params']['correlation']);
    }

    #[Test]
    public function theCursorOfAFullPageIsTheLastKeptEntry(): void
    {
        $entries = [self::entry(1), self::entry(2), self::entry(3)];
        $page = self::service(true, new ListAuditSource('charta/identity', $entries))->list(self::principal(), new AuditFilter(limit: 2));

        self::assertCount(2, $page->items);
        self::assertNotNull($page->nextCursor);
        $cursor = AuditCursor::decode($page->nextCursor);
        self::assertTrue($cursor->id->equals($page->items[1]['entry']->id));
    }
}
