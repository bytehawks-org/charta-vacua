<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Database\Audit;

use ChartaVacua\Database\Audit\AuditActorKind;
use ChartaVacua\Database\Audit\AuditEntry;
use ChartaVacua\Database\Audit\AuditOutcome;
use ChartaVacua\Database\Audit\AuditTable;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Tests\Fixtures\Database\RecordingConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../fixtures/database/RecordingConnection.php';

#[CoversClass(AuditTable::class)]
#[CoversClass(AuditEntry::class)]
final class AuditTableTest extends TestCase
{
    /**
     * @param array<string, scalar|list<scalar|null>|null> $details
     */
    private static function entry(array $details = [], AuditActorKind $kind = AuditActorKind::User, ?Uuid $actor = null): AuditEntry
    {
        $actor ??= $kind === AuditActorKind::Cli || $kind === AuditActorKind::System ? null : Uuid::generate();

        return new AuditEntry(Uuid::generate(), new \DateTimeImmutable('2026-12-18T10:00:00.123456+00:00'), $actor, $kind, 'identity.auth.login', 'user', 'abc', AuditOutcome::Success, 'corr-1', $details);
    }

    #[Test]
    public function appendInsertsThroughTheGivenConnectionWithTheQuotedTable(): void
    {
        $connection = new RecordingConnection();
        $entry = self::entry(['role' => 'admin', 'permissions' => ['a.b.c', 'd.e.f'], 'note' => null, 'count' => 3]);

        AuditTable::append($connection, 'cv_identity_audit', $entry);

        self::assertCount(1, $connection->statements);
        $statement = $connection->statements[0];
        self::assertStringStartsWith('INSERT INTO "cv_identity_audit" (', $statement['sql']);
        self::assertSame($entry->id, $statement['params']['id']);
        self::assertSame('2026-12-18 10:00:00.123456+00', $statement['params']['at']);
        self::assertSame('user', $statement['params']['kind']);
        self::assertSame('identity.auth.login', $statement['params']['action']);
        self::assertSame('corr-1', $statement['params']['correlation']);
        self::assertSame('{"role":"admin","permissions":["a.b.c","d.e.f"],"note":null,"count":3}', $statement['params']['details']);
        // Values never appear in the SQL text.
        self::assertStringNotContainsString('admin', $statement['sql']);
    }

    #[Test]
    public function noDetailsEncodeAsAnEmptyJsonObject(): void
    {
        $connection = new RecordingConnection();

        AuditTable::append($connection, 'cv_identity_audit', self::entry());

        self::assertSame('{}', $connection->statements[0]['params']['details']);
    }

    #[Test]
    public function theOperatorIsStoredWithANullActorId(): void
    {
        $connection = new RecordingConnection();

        AuditTable::append($connection, 'cv_identity_audit', self::entry([], AuditActorKind::Cli));

        self::assertNull($connection->statements[0]['params']['actor']);
        self::assertSame('cli', $connection->statements[0]['params']['kind']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badTables(): iterable
    {
        yield 'no prefix' => ['identity_audit'];
        yield 'no suffix' => ['cv_identity_log'];
        yield 'upper case' => ['cv_Identity_audit'];
        yield 'injection' => ['cv_identity_audit"; DROP TABLE x; --'];
        yield 'schema' => ['public.cv_identity_audit'];
        yield 'trailing newline' => ["cv_identity_audit\n"];
        yield 'too long' => ['cv_' . str_repeat('a', 60) . '_audit'];
        yield 'empty module' => ['cv__audit_'];
    }

    #[Test]
    #[DataProvider('badTables')]
    public function aTableNameThatIsNotAnAuditTableIsRefusedBeforeAnyStatement(string $table): void
    {
        $connection = new RecordingConnection();

        try {
            AuditTable::append($connection, $table, self::entry());
            self::fail('Expected a refusal.');
        } catch (\InvalidArgumentException) {
            self::assertSame([], $connection->statements);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function secretKeys(): iterable
    {
        yield 'password' => ['password'];
        yield 'upper case' => ['PASSWORD'];
        yield 'new password' => ['newPassword'];
        yield 'token' => ['token'];
        yield 'token value' => ['tokenValue'];
        yield 'secret' => ['clientSecret'];
        yield 'code' => ['code'];
        yield 'recovery code' => ['recoveryCode'];
        yield 'csrf' => ['csrfToken'];
        yield 'mixed case' => ['X_CsRf'];
    }

    #[Test]
    #[DataProvider('secretKeys')]
    public function aDetailsKeyThatLooksSecretIsRejected(string $key): void
    {
        $connection = new RecordingConnection();

        $this->expectException(\LogicException::class);
        try {
            AuditTable::append($connection, 'cv_identity_audit', self::entry([$key => 'x']));
        } finally {
            self::assertSame([], $connection->statements);
        }
    }

    #[Test]
    public function theTokenIdentifierKeyIsAllowed(): void
    {
        $connection = new RecordingConnection();

        AuditTable::append($connection, 'cv_identity_audit', self::entry(['tokenId' => '0198-abc']));

        self::assertSame('{"tokenId":"0198-abc"}', $connection->statements[0]['params']['details']);
    }

    #[Test]
    public function aNestedMapOrAnObjectIsRejected(): void
    {
        $this->expectException(\LogicException::class);

        // Built by reflection: the constructor type forbids a nested map, and the writer must still refuse it.
        $entry = (new \ReflectionClass(AuditEntry::class))->newInstanceArgs([
            Uuid::generate(), new \DateTimeImmutable(), null, AuditActorKind::Cli, 'identity.user.create', null, null, AuditOutcome::Success, null, ['nested' => ['a' => 1]],
        ]);
        AuditTable::append(new RecordingConnection(), 'cv_identity_audit', $entry);
    }

    #[Test]
    public function anEntryRefusesAnActionThatIsNotADottedName(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new AuditEntry(Uuid::generate(), new \DateTimeImmutable(), null, AuditActorKind::Cli, 'Login', null, null, AuditOutcome::Success, null);
    }

    #[Test]
    public function anEntryRefusesAnActorIdForTheOperatorAndTheSystem(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new AuditEntry(Uuid::generate(), new \DateTimeImmutable(), Uuid::generate(), AuditActorKind::Cli, 'identity.user.create', null, null, AuditOutcome::Success, null);
    }
}
