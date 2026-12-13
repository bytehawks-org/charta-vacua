<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Database;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\DatabaseErrorCode;
use ChartaVacua\Database\DatabaseException;
use ChartaVacua\Database\PdoConnection;
use ChartaVacua\Database\TransactionManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/TestDatabase.php';

/**
 * Transactions and retry on a real engine. Concrete classes name the engine.
 */
abstract class TransactionCases extends TestCase
{
    private static ?TestDatabase $db = null;

    /** @var list<int> */
    private array $sleeps = [];

    abstract protected static function dsnVariable(): string;

    public static function setUpBeforeClass(): void
    {
        self::$db = TestDatabase::create(static::dsnVariable());
        $c = new PdoConnection(self::$db->settings());
        $c->execute('CREATE TABLE tx_item (id serial PRIMARY KEY, name text UNIQUE NOT NULL)');
        $c->execute('CREATE TABLE ser (id serial PRIMARY KEY, grp int NOT NULL)');
        $c->execute('CREATE TABLE dl (id int PRIMARY KEY, v int NOT NULL)');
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

    /** Always throws. The int return type keeps static analysis from treating the caller as dead code. */
    private static function throwing(\Throwable $e): int
    {
        throw $e;
    }

    private function manager(PdoConnection $c): TransactionManager
    {
        return new TransactionManager(
            $c,
            function (int $us): void {
                $this->sleeps[] = $us;
            },
            static fn(int $min, int $max): int => $max,
        );
    }

    private static function rowsNamed(PdoConnection $c, string $name): int
    {
        return (int) ($c->fetchOne('SELECT count(*) AS n FROM tx_item WHERE name = :n', ['n' => $name])['n'] ?? -1);
    }

    #[Test]
    public function aCommittedChangeIsVisibleToAnotherSession(): void
    {
        $a = new PdoConnection(self::db()->settings());
        $b = new PdoConnection(self::db()->settings());

        $this->manager($a)->run(static function (Connection $db) use ($b): void {
            $db->execute('INSERT INTO tx_item (name) VALUES (:n)', ['n' => 'committed']);
            self::assertSame(0, self::rowsNamed($b, 'committed')); // Not visible before commit.
        });

        self::assertSame(1, self::rowsNamed($b, 'committed'));
        self::assertFalse($a->inTransaction());
    }

    #[Test]
    public function anExceptionRollsBackAndPassesThrough(): void
    {
        $a = new PdoConnection(self::db()->settings());

        try {
            $this->manager($a)->run(static function (Connection $db): int {
                $db->execute('INSERT INTO tx_item (name) VALUES (:n)', ['n' => 'rolled-back']);

                return self::throwing(new \DomainException('boom'));
            });
            self::fail('Expected DomainException.');
        } catch (\DomainException) {
            self::assertSame(0, self::rowsNamed($a, 'rolled-back'));
            self::assertFalse($a->inTransaction());
        }
    }

    #[Test]
    public function aDatabaseFailureRollsBackTheWholeUnit(): void
    {
        $a = new PdoConnection(self::db()->settings());
        $a->execute('INSERT INTO tx_item (name) VALUES (:n)', ['n' => 'dup']);

        try {
            $this->manager($a)->run(static function (Connection $db): void {
                $db->execute('INSERT INTO tx_item (name) VALUES (:n)', ['n' => 'before-dup']);
                $db->execute('INSERT INTO tx_item (name) VALUES (:n)', ['n' => 'dup']);
            });
            self::fail('Expected DatabaseException.');
        } catch (DatabaseException $e) {
            self::assertSame(DatabaseErrorCode::IntegrityViolation, $e->errorCode);
            self::assertSame(0, self::rowsNamed($a, 'before-dup'));
        }
    }

    #[Test]
    public function aNestedRunJoinsAndTheOuterRollbackUndoesBoth(): void
    {
        $a = new PdoConnection(self::db()->settings());
        $m = $this->manager($a);

        try {
            $m->run(static function (Connection $db) use ($m): void {
                $db->execute('INSERT INTO tx_item (name) VALUES (:n)', ['n' => 'outer']);
                $m->run(static function (Connection $inner): void {
                    $inner->execute('INSERT INTO tx_item (name) VALUES (:n)', ['n' => 'inner']);
                });
                self::throwing(new \DomainException('outer fails'));
            });
            self::fail('Expected DomainException.');
        } catch (\DomainException) {
            self::assertSame(0, self::rowsNamed($a, 'outer'));
            self::assertSame(0, self::rowsNamed($a, 'inner'));
        }
    }

    #[Test]
    public function aNestedRunCommitsOnlyWithTheOuterOne(): void
    {
        $a = new PdoConnection(self::db()->settings());
        $b = new PdoConnection(self::db()->settings());
        $m = $this->manager($a);

        $m->run(static function (Connection $db) use ($m, $b): void {
            $m->run(static function (Connection $inner): void {
                $inner->execute('INSERT INTO tx_item (name) VALUES (:n)', ['n' => 'joined']);
            });
            self::assertSame(0, self::rowsNamed($b, 'joined')); // The inner run did not commit.
        });

        self::assertSame(1, self::rowsNamed($b, 'joined'));
    }

    #[Test]
    public function retryIsRefusedInsideATransaction(): void
    {
        $a = new PdoConnection(self::db()->settings());
        $m = $this->manager($a);

        try {
            $m->run(static function (Connection $db) use ($m): void {
                $db->execute('INSERT INTO tx_item (name) VALUES (:n)', ['n' => 'no-retry-inside']);
                $m->runWithRetry(static fn(Connection $inner): int => 1);
            });
            self::fail('Expected DatabaseException.');
        } catch (DatabaseException $e) {
            self::assertSame(DatabaseErrorCode::TransactionAlreadyActive, $e->errorCode);
            self::assertSame(0, self::rowsNamed($a, 'no-retry-inside'));
        }
    }

    #[Test]
    public function aNonRetryableFailureRunsOnce(): void
    {
        $a = new PdoConnection(self::db()->settings());
        $a->execute('INSERT INTO tx_item (name) VALUES (:n)', ['n' => 'once']);
        $attempts = 0;

        try {
            $this->manager($a)->runWithRetry(static function (Connection $db) use (&$attempts): void {
                ++$attempts;
                $db->execute('INSERT INTO tx_item (name) VALUES (:n)', ['n' => 'once']);
            });
            self::fail('Expected DatabaseException.');
        } catch (DatabaseException) {
            self::assertSame(1, $attempts);
            self::assertSame([], $this->sleeps);
        }
    }

    #[Test]
    public function aForcedSerializationFailureIsRetried(): void
    {
        $x = new PdoConnection(self::db()->settings());
        $y = new PdoConnection(self::db()->settings());
        $attempts = 0;

        // Write skew: X reads group 2 and writes group 1, Y reads group 1 and writes
        // group 2. Y commits first, so SERIALIZABLE aborts X with SQLSTATE 40001.
        $this->manager($x)->runWithRetry(static function (Connection $db) use ($y, &$attempts): void {
            ++$attempts;
            $db->execute('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
            $db->fetchOne('SELECT count(*) AS n FROM ser WHERE grp = 2');
            if ($attempts === 1) {
                $y->begin();
                $y->execute('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
                $y->fetchOne('SELECT count(*) AS n FROM ser WHERE grp = 1');
                $y->execute('INSERT INTO ser (grp) VALUES (2)');
                $y->commit();
            }
            $db->execute('INSERT INTO ser (grp) VALUES (1)');
        });

        self::assertSame(2, $attempts);
        self::assertSame([20000], $this->sleeps); // Ceiling of the first backoff, stubbed random.
        self::assertSame([['grp' => 1], ['grp' => 2]], $x->fetchAll('SELECT grp FROM ser ORDER BY grp'));
    }

    #[Test]
    public function aDeadlockIsRetried(): void
    {
        $x = new PdoConnection(self::db()->settings());
        $x->execute('INSERT INTO dl (id, v) VALUES (1, 0), (2, 0)');
        $attempts = 0;
        $peer = null;
        $pipes = [];

        $this->manager($x)->runWithRetry(function (Connection $db) use (&$attempts, &$peer, &$pipes): void {
            ++$attempts;
            $db->execute("SET LOCAL deadlock_timeout = '1s'");
            $db->execute('UPDATE dl SET v = v + 1 WHERE id = 1');
            if ($attempts === 1) {
                $peer = $this->startPeer($pipes);
                $line = stream_get_line($pipes[1], 100, "\n");
                self::assertSame('ready', $line);
            }
            $db->execute('UPDATE dl SET v = v + 1 WHERE id = 2'); // Attempt 1: SQLSTATE 40P01 after about 1 s.
        });

        self::assertNotNull($peer);
        self::assertSame(0, proc_close($peer), 'The peer process failed.');
        self::assertSame(2, $attempts);
        self::assertCount(1, $this->sleeps);
        self::assertSame([['id' => 1, 'v' => 2], ['id' => 2, 'v' => 2]], $x->fetchAll('SELECT id, v FROM dl ORDER BY id'));
    }

    #[Test]
    public function aKilledConnectionDuringCommitHasAnUnknownOutcomeAndIsNotRetried(): void
    {
        $x = new PdoConnection(self::db()->settings());
        $killer = self::db()->pdo();
        $attempts = 0;

        try {
            $this->manager($x)->runWithRetry(static function (Connection $db) use ($killer, &$attempts): void {
                ++$attempts;
                $db->execute('INSERT INTO tx_item (name) VALUES (:n)', ['n' => 'killed']);
                $pid = (int) ($db->fetchOne('SELECT pg_backend_pid() AS pid')['pid'] ?? 0);
                $killer->exec('SELECT pg_terminate_backend(' . $pid . ')');
                usleep(200000); // Let the backend exit before COMMIT.
            });
            self::fail('Expected DatabaseException.');
        } catch (DatabaseException $e) {
            self::assertSame(DatabaseErrorCode::TransactionOutcomeUnknown, $e->errorCode);
            self::assertStringStartsWith('08', (string) $e->sqlState);
            self::assertSame(1, $attempts);
            self::assertSame([], $this->sleeps);
        }
        self::assertSame(0, self::rowsNamed(new PdoConnection(self::db()->settings()), 'killed')); // The server rolled the work back.
    }

    /**
     * @param array<int, resource> $pipes
     *
     * @return resource
     */
    private function startPeer(array &$pipes)
    {
        $db = self::db();
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/deadlock_peer.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            array_merge(getenv(), [
                'CHARTA_PEER_HOST' => $db->host(),
                'CHARTA_PEER_PORT' => (string) $db->port(),
                'CHARTA_PEER_DBNAME' => $db->name,
                'CHARTA_PEER_USER' => $db->user(),
                'CHARTA_PEER_PASSWORD' => $db->password(),
            ]),
        );
        self::assertIsResource($process);
        stream_set_timeout($pipes[1], 20);

        return $process;
    }
}
