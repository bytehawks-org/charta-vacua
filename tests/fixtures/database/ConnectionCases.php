<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Database;

use ChartaVacua\Database\DatabaseErrorCode;
use ChartaVacua\Database\DatabaseException;
use ChartaVacua\Database\DatabaseSettings;
use ChartaVacua\Database\PdoConnection;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Session settings, laziness and error mapping on a real engine.
 * Concrete classes name the engine.
 */
require_once __DIR__ . '/TestDatabase.php';

abstract class ConnectionCases extends TestCase
{
    private static ?TestDatabase $db = null;

    abstract protected static function dsnVariable(): string;

    abstract protected static function expectedMajor(): int;

    public static function setUpBeforeClass(): void
    {
        self::$db = TestDatabase::create(static::dsnVariable());
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->drop();
        self::$db = null;
    }

    private static function db(): TestDatabase
    {
        return self::$db ?? throw new \LogicException('No database.');
    }

    #[Test]
    public function theSessionSettingsAreApplied(): void
    {
        $c = new PdoConnection(self::db()->settings(12345));

        $row = $c->fetchOne("SELECT current_setting('TimeZone') AS tz, current_setting('client_encoding') AS enc, current_setting('application_name') AS app, current_setting('statement_timeout') AS st, current_setting('server_version_num')::int AS ver, version() AS v");

        self::assertNotNull($row);
        self::assertSame('UTC', $row['tz']);
        self::assertSame('UTF8', $row['enc']);
        self::assertSame('charta', $row['app']);
        self::assertSame('12345ms', $row['st']);
        self::assertSame(static::expectedMajor(), intdiv((int) $row['ver'], 10000));
    }

    #[Test]
    public function aZeroTimeoutDisablesTheStatementTimeout(): void
    {
        $row = (new PdoConnection(self::db()->settings(0)))->fetchOne("SELECT current_setting('statement_timeout') AS st");

        self::assertSame('0', $row['st'] ?? null);
    }

    #[Test]
    public function theConnectionIsLazyAndFailsOnFirstUse(): void
    {
        $settings = new DatabaseSettings('127.0.0.1', 1, 'nodb', 'u', 'pw-secret-x', 'disable', '', '', 1000);
        $c = new PdoConnection($settings); // Does not throw.

        self::assertFalse($c->inTransaction());
        try {
            $c->fetchOne('SELECT 1');
            self::fail('Expected DatabaseException.');
        } catch (DatabaseException $e) {
            self::assertSame(DatabaseErrorCode::ConnectionFailed, $e->errorCode);
            self::assertStringNotContainsString('pw-secret-x', (string) $e);
        }
    }

    #[Test]
    public function aWrongPasswordIsAConnectionFailureWithoutLeaks(): void
    {
        $good = self::db()->settings();
        $bad = new DatabaseSettings($good->host, $good->port, $good->name, $good->user, 'wrong-pw-marker', 'prefer', '', '', 1000);

        try {
            (new PdoConnection($bad))->fetchOne('SELECT 1');
            self::fail('Expected DatabaseException.');
        } catch (DatabaseException $e) {
            self::assertSame(DatabaseErrorCode::ConnectionFailed, $e->errorCode);
            self::assertStringNotContainsString('wrong-pw-marker', (string) $e);
        }
    }

    #[Test]
    public function aUniqueViolationKeepsTheSqlStateOnly(): void
    {
        $c = new PdoConnection(self::db()->settings());
        $c->execute('CREATE TABLE err_unique (email text PRIMARY KEY)');
        $c->execute('INSERT INTO err_unique (email) VALUES (:email)', ['email' => 'secret-person@example.com']);

        try {
            $c->execute('INSERT INTO err_unique (email) VALUES (:email)', ['email' => 'secret-person@example.com']);
            self::fail('Expected DatabaseException.');
        } catch (DatabaseException $e) {
            self::assertSame(DatabaseErrorCode::IntegrityViolation, $e->errorCode);
            self::assertSame('23505', $e->sqlState);
            self::assertSame(['sqlstate' => '23505'], $e->context());
            self::assertNull($e->getPrevious());
            // The driver message names the key value; our exception must not, nor the SQL.
            $text = (string) $e;
            self::assertStringNotContainsString('secret-person', $text);
            self::assertStringNotContainsString('err_unique', $text);
            self::assertStringNotContainsString('INSERT', $text);
        }
    }

    #[Test]
    public function aSyntaxErrorDoesNotLeakTheSqlOrTheValues(): void
    {
        $c = new PdoConnection(self::db()->settings());

        try {
            $c->fetchAll('SELEKT secret_column_marker FROM nowhere WHERE x = :v', ['v' => 'value-marker-123']);
            self::fail('Expected DatabaseException.');
        } catch (DatabaseException $e) {
            self::assertSame(DatabaseErrorCode::QueryFailed, $e->errorCode);
            self::assertSame('42601', $e->sqlState);
            $text = (string) $e;
            self::assertStringNotContainsString('secret_column_marker', $text);
            self::assertStringNotContainsString('value-marker-123', $text);
        }
    }

    #[Test]
    public function theStatementTimeoutIsMapped(): void
    {
        $c = new PdoConnection(self::db()->settings(100));

        try {
            $c->fetchOne('SELECT pg_sleep(5)');
            self::fail('Expected DatabaseException.');
        } catch (DatabaseException $e) {
            self::assertSame(DatabaseErrorCode::StatementTimeout, $e->errorCode);
            self::assertSame('57014', $e->sqlState);
        }
    }

    #[Test]
    public function aMissingBindingIsAQueryFailureNotAnUncaughtPdoError(): void
    {
        $c = new PdoConnection(self::db()->settings());

        $this->expectException(DatabaseException::class);
        $c->fetchOne('SELECT :a::int', []);
    }
}
