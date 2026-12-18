<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Identity;

use ChartaVacua\Database\DatabaseException;
use ChartaVacua\Database\Uuid;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/IdentityDatabase.php';

/**
 * Migration 0001 of `charta/identity` on a real engine (ADR-025 section 2): the
 * tables, the journal and the constraints, with real inserts. Concrete classes name the engine.
 */
abstract class IdentityMigrationCases extends TestCase
{
    private static ?IdentityDatabase $db = null;

    abstract protected static function dsnVariable(): string;

    public static function setUpBeforeClass(): void
    {
        self::$db = IdentityDatabase::create(static::dsnVariable());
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

    private static function db(): IdentityDatabase
    {
        return self::$db ?? throw new \LogicException('No database.');
    }

    /**
     * @param array<string, scalar|null> $overrides
     */
    private static function insertUser(array $overrides = []): string
    {
        $row = [
            'id' => Uuid::generate()->toString(),
            'username' => 'user-' . bin2hex(random_bytes(4)),
            'email' => null,
            'display_name' => 'A User',
            'status' => 'active',
            'hash' => null,
            'changed' => null,
            ...$overrides,
        ];
        self::db()->connection()->execute(
            'INSERT INTO cv_identity_user (id, username, email, display_name, status, password_hash, password_changed_at)
             VALUES (:id, :username, :email, :display_name, :status, :hash, CAST(:changed AS timestamptz))',
            $row,
        );

        return (string) $row['id'];
    }

    private static function sqlState(\Closure $work): string
    {
        try {
            $work();
        } catch (DatabaseException $e) {
            return (string) $e->sqlState;
        }
        self::fail('Expected a database failure.');
    }

    #[Test]
    public function theTablesAndTheJournalExist(): void
    {
        $c = self::db()->connection();

        $tables = array_column($c->fetchAll("SELECT table_name FROM information_schema.tables WHERE table_name LIKE 'cv_identity_%' ORDER BY table_name"), 'table_name');
        self::assertSame(['cv_identity_audit', 'cv_identity_mfa_totp', 'cv_identity_password_reset', 'cv_identity_recovery_code', 'cv_identity_role', 'cv_identity_role_permission', 'cv_identity_session', 'cv_identity_throttle', 'cv_identity_token', 'cv_identity_user', 'cv_identity_user_role'], $tables);

        $owners = array_column($c->fetchAll('SELECT DISTINCT owner FROM cv_core_migration ORDER BY owner'), 'owner');
        self::assertContains('charta/identity', $owners);
    }

    #[Test]
    public function onlyTheAdminRoleHoldsTheApiDocsPermission(): void
    {
        $rows = self::db()->connection()->fetchAll("SELECT role_key FROM cv_identity_role_permission WHERE permission = 'core.api_docs.read' ORDER BY role_key");

        self::assertSame(['admin'], array_column($rows, 'role_key'));
    }

    #[Test]
    public function theApiDocsGrantIsIdempotent(): void
    {
        $c = self::db()->connection();
        // The statement of migration 0007 again, as a second run would do: no error and no second row.
        $sql = (string) file_get_contents(__DIR__ . '/../../../packages/identity/migrations/pgsql/0007_api_docs_permission.sql');
        $c->execute($sql);

        $row = $c->fetchOne("SELECT count(*) AS n FROM cv_identity_role_permission WHERE permission = 'core.api_docs.read'");
        self::assertNotNull($row);
        self::assertSame(1, (int) $row['n']);
        $journal = $c->fetchOne("SELECT count(*) AS n FROM cv_core_migration WHERE owner = 'charta/identity' AND name = 'api_docs_permission' AND status = 'succeeded'");
        self::assertNotNull($journal);
        self::assertSame(1, (int) $journal['n']);
    }

    #[Test]
    public function aMinimalUserCanBeInserted(): void
    {
        self::insertUser(['username' => 'alice']);

        $row = self::db()->connection()->fetchOne('SELECT status, email, password_hash, last_login_at, created_at FROM cv_identity_user WHERE username = :u', ['u' => 'alice']);
        self::assertNotNull($row);
        self::assertSame('active', $row['status']);
        self::assertNull($row['email']);
        self::assertNull($row['last_login_at']);
        self::assertNotNull($row['created_at']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badUsernames(): iterable
    {
        yield 'upper case' => ['Alice'];
        yield 'too short' => ['ab'];
        yield 'too long' => [str_repeat('a', 65)];
        yield 'space' => ['a b c'];
        yield 'at' => ['a@b.c'];
        yield 'trailing newline' => ["alice\n"];
    }

    #[Test]
    #[DataProvider('badUsernames')]
    public function theUsernameFormatIsEnforced(string $username): void
    {
        self::assertSame('23514', self::sqlState(static fn() => self::insertUser(['username' => $username])));
    }

    #[Test]
    public function theUsernameIsUnique(): void
    {
        self::insertUser(['username' => 'alice']);

        self::assertSame('23505', self::sqlState(static fn() => self::insertUser(['username' => 'alice'])));
    }

    #[Test]
    public function theEmailIsUniqueAndMustBeLowercase(): void
    {
        self::insertUser(['username' => 'alice', 'email' => 'alice@example.com']);

        self::assertSame('23505', self::sqlState(static fn() => self::insertUser(['username' => 'bob', 'email' => 'alice@example.com'])));
        self::assertSame('23514', self::sqlState(static fn() => self::insertUser(['username' => 'carol', 'email' => 'Carol@Example.com'])));
        self::assertSame('23514', self::sqlState(static fn() => self::insertUser(['username' => 'dave', 'email' => ''])));
        // Several users without an email are allowed (NULL is not equal to NULL).
        self::insertUser(['username' => 'erin']);
        self::insertUser(['username' => 'frank']);
        self::addToAssertionCount(1);
    }

    #[Test]
    public function theStatusAndTheDisplayNameAreChecked(): void
    {
        self::assertSame('23514', self::sqlState(static fn() => self::insertUser(['username' => 'alice', 'status' => 'deleted'])));
        self::assertSame('23514', self::sqlState(static fn() => self::insertUser(['username' => 'bob', 'display_name' => ''])));
        self::assertSame('23514', self::sqlState(static fn() => self::insertUser(['username' => 'carol', 'display_name' => str_repeat('x', 201)])));
        self::insertUser(['username' => 'dave', 'display_name' => str_repeat('x', 200), 'status' => 'disabled']);
        self::addToAssertionCount(1);
    }

    #[Test]
    public function aPasswordHashAndItsTimestampComeTogether(): void
    {
        self::assertSame('23514', self::sqlState(static fn() => self::insertUser(['username' => 'alice', 'hash' => '$argon2id$x'])));
        self::assertSame('23514', self::sqlState(static fn() => self::insertUser(['username' => 'bob', 'changed' => '2026-12-15 10:00:00+00'])));
        self::insertUser(['username' => 'carol', 'hash' => '$argon2id$x', 'changed' => '2026-12-15 10:00:00+00']);
        self::addToAssertionCount(1);
    }

    /**
     * @param array<string, scalar|null> $overrides
     */
    private static function insertReset(string $userId, array $overrides = []): void
    {
        $row = [
            'id' => Uuid::generate()->toString(),
            'user' => $userId,
            'hash' => bin2hex(random_bytes(32)),
            'expires' => '2026-12-15 11:00:00+00',
            'kind' => 'cli',
            'issuer' => null,
            ...$overrides,
        ];
        self::db()->connection()->execute(
            "INSERT INTO cv_identity_password_reset (id, user_id, token_hash, created_at, expires_at, issued_by_kind, issued_by)
             VALUES (:id, :user, decode(:hash, 'hex'), CAST('2026-12-15 10:00:00+00' AS timestamptz), CAST(:expires AS timestamptz), :kind, :issuer)",
            $row,
        );
    }

    #[Test]
    public function resetTokenConstraints(): void
    {
        $user = self::insertUser(['username' => 'alice']);
        $admin = self::insertUser(['username' => 'admin']);
        $hash = bin2hex(random_bytes(32));

        self::insertReset($user, ['hash' => $hash]);
        self::assertSame('23505', self::sqlState(static fn() => self::insertReset($user, ['hash' => $hash])), 'The token hash is unique.');
        self::assertSame('23514', self::sqlState(static fn() => self::insertReset($user, ['hash' => bin2hex(random_bytes(31))])), 'The hash has 32 bytes.');
        self::assertSame('23514', self::sqlState(static fn() => self::insertReset($user, ['expires' => '2026-12-15 10:00:00+00'])), 'The expiry is after the creation.');
        self::assertSame('23514', self::sqlState(static fn() => self::insertReset($user, ['kind' => 'email'])));
        self::assertSame('23514', self::sqlState(static fn() => self::insertReset($user, ['kind' => 'user', 'issuer' => null])), 'A user issuer needs an ID.');
        self::assertSame('23514', self::sqlState(static fn() => self::insertReset($user, ['kind' => 'cli', 'issuer' => $admin])), 'A CLI token has no issuer.');
        self::assertSame('23503', self::sqlState(static fn() => self::insertReset(Uuid::generate()->toString())), 'The user must exist.');
        self::insertReset($user, ['kind' => 'user', 'issuer' => $admin]);
        self::addToAssertionCount(1);
    }

    #[Test]
    public function deletingAUserDeletesItsResetTokens(): void
    {
        $user = self::insertUser(['username' => 'alice']);
        self::insertReset($user);
        $c = self::db()->connection();

        $c->execute('DELETE FROM cv_identity_user WHERE id = :id', ['id' => $user]);

        self::assertSame(0, (int) ($c->fetchOne('SELECT count(*) AS n FROM cv_identity_password_reset')['n'] ?? -1));
    }

    #[Test]
    public function noForeignKeyLeavesTheModule(): void
    {
        $rows = self::db()->connection()->fetchAll(
            "SELECT conrelid::regclass::text AS source, confrelid::regclass::text AS target
               FROM pg_constraint
              WHERE contype = 'f' AND (conrelid::regclass::text LIKE 'cv_identity_%' OR confrelid::regclass::text LIKE 'cv_identity_%')",
        );

        foreach ($rows as $row) {
            self::assertStringStartsWith('cv_identity_', (string) $row['source']);
            self::assertStringStartsWith('cv_identity_', (string) $row['target']);
        }
        // password_reset, session, token, mfa_totp and recovery_code reference cv_identity_user; user_role references user and role; role_permission references role.
        self::assertCount(8, $rows);
    }
}
