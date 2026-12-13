<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Database;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\DatabaseErrorCode;
use ChartaVacua\Database\DatabaseException;
use ChartaVacua\Database\TransactionalConnection;
use ChartaVacua\Database\TransactionManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Logic tests with a scripted connection. The behavior against a real server is
 * in tests/integration/Database.
 */
#[CoversClass(TransactionManager::class)]
final class TransactionManagerTest extends TestCase
{
    /** @var list<int> */
    private array $sleeps = [];

    /** @var list<array{int, int}> */
    private array $randomCalls = [];

    /** Always throws. The int return type keeps static analysis from treating the caller as dead code. */
    private static function throwing(\Throwable $e): int
    {
        throw $e;
    }

    private function manager(ScriptedConnection $connection): TransactionManager
    {
        return new TransactionManager(
            $connection,
            function (int $us): void {
                $this->sleeps[] = $us;
            },
            function (int $min, int $max): int {
                $this->randomCalls[] = [$min, $max];

                return $max;
            },
        );
    }

    #[Test]
    public function runCommitsAndReturnsTheResult(): void
    {
        $c = new ScriptedConnection();

        $expected = 'result-' . uniqid();

        self::assertSame($expected, $this->manager($c)->run(static fn(Connection $db): string => $expected));
        self::assertSame(['begin', 'commit'], $c->log);
    }

    #[Test]
    public function runRollsBackAndRethrowsAnyThrowable(): void
    {
        $c = new ScriptedConnection();

        try {
            $this->manager($c)->run(static fn(Connection $db): int => self::throwing(new \DomainException('x')));
            self::fail('Expected DomainException.');
        } catch (\DomainException) {
            self::assertSame(['begin', 'rollback'], $c->log);
        }
    }

    #[Test]
    public function aNestedRunJoinsTheOuterTransaction(): void
    {
        $c = new ScriptedConnection();
        $m = $this->manager($c);

        $m->run(static fn(Connection $db): mixed => $m->run(static fn(Connection $db): int => 1));

        self::assertSame(['begin', 'commit'], $c->log);
    }

    #[Test]
    public function retryRepeatsOnSerializationFailureAndDeadlockOnly(): void
    {
        $c = new ScriptedConnection();
        $attempts = 0;
        $expected = 'result-' . uniqid();

        $result = $this->manager($c)->runWithRetry(static function (Connection $db) use (&$attempts, $expected): string {
            ++$attempts;
            if ($attempts === 1) {
                throw DatabaseException::fromSqlState('40001');
            }
            if ($attempts === 2) {
                throw DatabaseException::fromSqlState('40P01');
            }

            return $expected;
        });

        self::assertSame($expected, $result);
        self::assertSame(3, $attempts);
        self::assertSame(['begin', 'rollback', 'begin', 'rollback', 'begin', 'commit'], $c->log);
        // Full jitter: the random range is 0..ceiling, the ceiling doubles from 20 ms.
        self::assertSame([[0, 20], [0, 40]], $this->randomCalls);
        self::assertSame([20000, 40000], $this->sleeps);
    }

    #[Test]
    public function retryGivesUpAfterTheLastAttemptWithTheLastFailure(): void
    {
        $c = new ScriptedConnection();
        $attempts = 0;

        try {
            $this->manager($c)->runWithRetry(static function (Connection $db) use (&$attempts): int {
                ++$attempts;

                return self::throwing(DatabaseException::fromSqlState('40001'));
            });
            self::fail('Expected DatabaseException.');
        } catch (DatabaseException $e) {
            self::assertSame(DatabaseErrorCode::SerializationFailure, $e->errorCode);
            self::assertSame(3, $attempts);
            self::assertCount(2, $this->sleeps);
        }
    }

    #[Test]
    public function retryDoesNotRepeatOtherFailures(): void
    {
        $c = new ScriptedConnection();
        $attempts = 0;

        try {
            $this->manager($c)->runWithRetry(static function (Connection $db) use (&$attempts): int {
                ++$attempts;

                return self::throwing(DatabaseException::fromSqlState('23505'));
            });
            self::fail('Expected DatabaseException.');
        } catch (DatabaseException) {
            self::assertSame(1, $attempts);
            self::assertSame([], $this->sleeps);
        }
    }

    #[Test]
    public function aRetryableFailureAtCommitIsRetried(): void
    {
        $c = new ScriptedConnection();
        $c->commitFailures = [DatabaseException::fromSqlState('40001')];

        $this->manager($c)->runWithRetry(static fn(Connection $db): int => 1);

        self::assertSame(['begin', 'commit!', 'begin', 'commit'], $c->log);
    }

    #[Test]
    public function aConnectionFailureDuringCommitIsNeverRetried(): void
    {
        $c = new ScriptedConnection();
        $c->commitFailures = [DatabaseException::fromSqlState('08006')];
        $attempts = 0;

        try {
            $this->manager($c)->runWithRetry(static function (Connection $db) use (&$attempts): int {
                ++$attempts;

                return 1;
            });
            self::fail('Expected DatabaseException.');
        } catch (DatabaseException $e) {
            self::assertSame(DatabaseErrorCode::TransactionOutcomeUnknown, $e->errorCode);
            self::assertSame('08006', $e->sqlState);
            self::assertSame(1, $attempts);
            self::assertSame([], $this->sleeps);
        }
    }

    #[Test]
    public function retryInsideATransactionIsRefused(): void
    {
        $c = new ScriptedConnection();
        $m = $this->manager($c);

        try {
            $m->run(static fn(Connection $db): mixed => $m->runWithRetry(static fn(Connection $db): int => 1));
            self::fail('Expected DatabaseException.');
        } catch (DatabaseException $e) {
            self::assertSame(DatabaseErrorCode::TransactionAlreadyActive, $e->errorCode);
            self::assertSame(['begin', 'rollback'], $c->log);
        }
    }

    #[Test]
    public function aFailedRollbackKeepsTheOriginalFailure(): void
    {
        $c = new ScriptedConnection();
        $c->rollbackFails = true;

        $this->expectException(\DomainException::class);
        $this->manager($c)->run(static fn(Connection $db): int => self::throwing(new \DomainException('original')));
    }
}

/**
 * Scripted connection: records calls, can fail commit and rollback.
 */
final class ScriptedConnection implements TransactionalConnection
{
    /** @var list<string> */
    public array $log = [];

    /** @var list<DatabaseException> failures for the next commits, in order */
    public array $commitFailures = [];

    public bool $rollbackFails = false;

    private bool $open = false;

    public function execute(string $sql, array $params = []): int
    {
        return 0;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        return [];
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        return null;
    }

    public function begin(): void
    {
        $this->log[] = 'begin';
        $this->open = true;
    }

    public function commit(): void
    {
        $failure = array_shift($this->commitFailures);
        if ($failure !== null) {
            $this->log[] = 'commit!';
            $this->open = false;

            throw $failure;
        }
        $this->log[] = 'commit';
        $this->open = false;
    }

    public function rollBack(): void
    {
        $this->log[] = 'rollback';
        $this->open = false;
        if ($this->rollbackFails) {
            throw DatabaseException::fromSqlState('08006');
        }
    }

    public function inTransaction(): bool
    {
        return $this->open;
    }
}
