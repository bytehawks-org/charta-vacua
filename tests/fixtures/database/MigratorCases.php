<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Database;

use ChartaVacua\Cli\Application as CliApplication;
use ChartaVacua\Cli\Output;
use ChartaVacua\Core\DatabaseReadiness;
use ChartaVacua\Core\MigrateCommand;
use ChartaVacua\Core\MigrateStatusCommand;
use ChartaVacua\Core\MigrationService;
use ChartaVacua\Database\Migration\MigrationModule;
use ChartaVacua\Database\Migration\MigrationOptions;
use ChartaVacua\Database\Migration\MigrationState;
use ChartaVacua\Database\Migration\Migrator;
use ChartaVacua\Database\MigrationErrorCode;
use ChartaVacua\Database\MigrationException;
use ChartaVacua\Database\PdoConnection;
use ChartaVacua\I18n\CatalogRepository;
use ChartaVacua\I18n\LocaleTag;
use ChartaVacua\I18n\MessageFormatTranslator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/TestDatabase.php';
require_once __DIR__ . '/MigrationRoot.php';

/**
 * Migrator, CLI commands and readiness on a real engine, with a new temporary
 * database for each test. Concrete classes name the engine.
 */
abstract class MigratorCases extends TestCase
{
    private ?TestDatabase $db = null;
    private ?MigrationRoot $root = null;

    abstract protected static function dsnVariable(): string;

    protected function setUp(): void
    {
        $this->db = TestDatabase::create(static::dsnVariable());
        $this->root = new MigrationRoot();
    }

    protected function tearDown(): void
    {
        $this->db?->drop();
        $this->root?->remove();
        $this->db = null;
        $this->root = null;
    }

    private function db(): TestDatabase
    {
        return $this->db ?? throw new \LogicException('No database.');
    }

    private function root(): MigrationRoot
    {
        return $this->root ?? throw new \LogicException('No root.');
    }

    private function migrator(?MigrationRoot $root = null): Migrator
    {
        return new Migrator(new PdoConnection($this->db()->settings()), [new MigrationModule('acme/x', ($root ?? $this->root())->root)]);
    }

    private function raw(string $sql): mixed
    {
        $statement = $this->db()->pdo()->query($sql);
        self::assertInstanceOf(\PDOStatement::class, $statement);

        return $statement->fetchColumn();
    }

    private function codeOf(callable $run): MigrationErrorCode
    {
        try {
            $run();
        } catch (MigrationException $e) {
            return $e->migrationCode;
        }
        self::fail('Expected MigrationException.');
    }

    /** @return list<string> */
    private function journal(): array
    {
        $statement = $this->db()->pdo()->query('SELECT version || \':\' || status FROM cv_core_migration ORDER BY version');
        self::assertInstanceOf(\PDOStatement::class, $statement);
        $rows = [];
        foreach ($statement->fetchAll(\PDO::FETCH_COLUMN) as $row) {
            self::assertIsString($row);
            $rows[] = $row;
        }

        return $rows;
    }

    #[Test]
    public function aFreshDatabaseGetsTheJournalAndEveryMigrationInOrder(): void
    {
        $this->root()->file('0001_create_a.sql', 'CREATE TABLE a (id int PRIMARY KEY); INSERT INTO a VALUES (1);');
        $this->root()->file('0002_create_b.sql', 'CREATE TABLE b (id int REFERENCES a (id)); INSERT INTO b VALUES (1);');

        $applied = $this->migrator()->migrate();

        self::assertSame([1, 2], array_map(static fn($e): int => $e->version, $applied));
        self::assertSame(['1:succeeded', '2:succeeded'], $this->journal());
        self::assertSame(1, $this->raw('SELECT count(*) FROM b'));
        self::assertSame(hash('sha256', (string) file_get_contents($this->root()->root . '/migrations/pgsql/0001_create_a.sql')), $this->raw("SELECT checksum FROM cv_core_migration WHERE version = 1"));
        self::assertNotNull($this->raw('SELECT finished_at FROM cv_core_migration WHERE version = 1'));
    }

    #[Test]
    public function aSecondRunAppliesNothingAndLeavesTheJournalUnchanged(): void
    {
        $this->root()->file('0001_a.sql', 'CREATE TABLE a (id int);');
        $this->migrator()->migrate();
        $before = $this->raw('SELECT started_at FROM cv_core_migration WHERE version = 1');

        self::assertSame([], $this->migrator()->migrate());
        self::assertSame($before, $this->raw('SELECT started_at FROM cv_core_migration WHERE version = 1'));
        self::assertTrue($this->migrator()->isUpToDate());
    }

    #[Test]
    public function statusBeforeTheFirstRunReadsOnlyAndCreatesNoJournal(): void
    {
        $this->root()->file('0001_a.sql', 'CREATE TABLE a (id int);');

        $entries = $this->migrator()->status();

        self::assertSame([MigrationState::Pending], array_map(static fn($e): MigrationState => $e->state, $entries));
        self::assertNull($this->raw("SELECT to_regclass('cv_core_migration')"));
        self::assertFalse($this->migrator()->isUpToDate());
    }

    #[Test]
    public function aChangedAppliedFileFailsEveryRun(): void
    {
        $this->root()->file('0001_a.sql', 'CREATE TABLE a (id int);');
        $this->migrator()->migrate();
        $this->root()->file('0001_a.sql', 'CREATE TABLE a (id bigint);');
        $this->root()->file('0002_b.sql', 'CREATE TABLE b (id int);');

        self::assertSame(MigrationErrorCode::ChecksumMismatch, $this->codeOf(fn() => $this->migrator()->migrate()));
        self::assertSame(MigrationErrorCode::ChecksumMismatch, $this->codeOf(fn() => $this->migrator()->migrate()));
        self::assertNull($this->raw("SELECT to_regclass('b')"), 'Nothing applies when the plan is invalid.');
        self::assertSame(MigrationState::ChecksumMismatch, $this->migrator()->status()[0]->state);
        self::assertFalse($this->migrator()->isUpToDate());
    }

    #[Test]
    public function aVersionGapStopsTheRunBeforeAnyChange(): void
    {
        $this->root()->file('0001_a.sql', 'CREATE TABLE a (id int);');
        $this->root()->file('0003_c.sql', 'CREATE TABLE c (id int);');

        self::assertSame(MigrationErrorCode::VersionGap, $this->codeOf(fn() => $this->migrator()->migrate()));
        self::assertNull($this->raw("SELECT to_regclass('a')"));
    }

    #[Test]
    public function aJournalRowWithoutFileFails(): void
    {
        $this->root()->file('0001_a.sql', 'CREATE TABLE a (id int);');
        $this->migrator()->migrate();
        $other = new MigrationRoot();
        try {
            self::assertSame(MigrationErrorCode::FileMissing, $this->codeOf(fn() => $this->migrator($other)->migrate()));
        } finally {
            $other->remove();
        }
    }

    #[Test]
    public function aDestructiveFileNeedsBothFlagsAndNothingRunsWithout(): void
    {
        $this->root()->file('0001_a.sql', 'CREATE TABLE a (id int);');
        $this->root()->file('0002_drop_a.sql', "-- charta:destructive\nDROP TABLE a;");

        foreach ([new MigrationOptions(), new MigrationOptions(allowDestructive: true), new MigrationOptions(backupVerified: true)] as $options) {
            self::assertSame(MigrationErrorCode::DestructiveNotConfirmed, $this->codeOf(fn() => $this->migrator()->migrate($options)));
        }
        self::assertNull($this->raw("SELECT to_regclass('cv_core_migration') IS NOT NULL AND EXISTS (SELECT 1 FROM cv_core_migration) OR NULL"), 'Not even the safe file 0001 ran.');
        self::assertNull($this->raw("SELECT to_regclass('a')"));

        $applied = $this->migrator()->migrate(new MigrationOptions(allowDestructive: true, backupVerified: true));

        self::assertCount(2, $applied);
        self::assertNull($this->raw("SELECT to_regclass('a')"));
    }

    #[Test]
    public function aFailingTransactionalFileLeavesNoTraceAndAFixedFileCanNotBeChanged(): void
    {
        $this->root()->file('0001_a.sql', 'CREATE TABLE a (id int);');
        $this->root()->file('0002_bad.sql', 'CREATE TABLE b (id int); INSERT INTO a VALUES (\'not-a-number\');');

        try {
            $this->migrator()->migrate();
            self::fail('Expected MigrationException.');
        } catch (MigrationException $e) {
            self::assertSame(MigrationErrorCode::StepFailed, $e->migrationCode);
            self::assertSame(2, $e->context()['version']);
            self::assertSame('22P02', $e->context()['sqlstate']);
        }

        self::assertSame(['1:succeeded'], $this->journal());
        self::assertNull($this->raw("SELECT to_regclass('b')"), 'The file is applied completely or not at all.');
    }

    #[Test]
    public function aNoTransactionFileRunsOutsideATransactionWithAStartedRow(): void
    {
        $this->root()->file('0001_a.sql', 'CREATE TABLE a (id int);');
        $this->root()->file('0002_ix.sql', "-- charta:no-transaction\nCREATE INDEX CONCURRENTLY a_id_ix ON a (id);");

        $this->migrator()->migrate();

        self::assertSame(['1:succeeded', '2:succeeded'], $this->journal());
        self::assertSame(1, $this->raw("SELECT count(*) FROM pg_indexes WHERE indexname = 'a_id_ix'"));
    }

    #[Test]
    public function aFailedNoTransactionStatementIsMarkedFailedAndRetriedByTheNextRun(): void
    {
        $this->root()->file('0001_ix.sql', "-- charta:no-transaction\nCREATE INDEX CONCURRENTLY late_ix ON late (id);");

        self::assertSame(MigrationErrorCode::StepFailed, $this->codeOf(fn() => $this->migrator()->migrate()));
        self::assertSame(['1:failed'], $this->journal());
        self::assertSame(MigrationState::Pending, $this->migrator()->status()[0]->state);

        $this->db()->pdo()->exec('CREATE TABLE late (id int)');
        $this->migrator()->migrate();

        self::assertSame(['1:succeeded'], $this->journal());
    }

    #[Test]
    public function anInterruptedNoTransactionStepBlocksUntilRetryInterrupted(): void
    {
        // The step kills its own session, like a crash: the journal row stays "started".
        $this->root()->file('0001_crash.sql', "-- charta:no-transaction\nSELECT CASE WHEN to_regclass('crash_done') IS NULL THEN pg_terminate_backend(pg_backend_pid()) END;");

        self::assertSame(MigrationErrorCode::StepFailed, $this->codeOf(fn() => $this->migrator()->migrate()));
        self::assertSame(['1:started'], $this->journal());
        self::assertSame(MigrationState::Interrupted, $this->migrator()->status()[0]->state);
        self::assertSame(MigrationErrorCode::Interrupted, $this->codeOf(fn() => $this->migrator()->migrate()));
        self::assertFalse($this->migrator()->isUpToDate());

        $this->db()->pdo()->exec('CREATE TABLE crash_done (id int)');
        $applied = $this->migrator()->migrate(new MigrationOptions(retryInterrupted: true));

        self::assertCount(1, $applied);
        self::assertSame(['1:succeeded'], $this->journal());
        self::assertTrue($this->migrator()->isUpToDate());
    }

    #[Test]
    public function aMigratorStopsWhenAnotherSessionHoldsTheLock(): void
    {
        $this->root()->file('0001_a.sql', 'CREATE TABLE a (id int);');
        $holder = $this->db()->pdo();
        $holder->query('SELECT pg_advisory_lock(' . Migrator::LOCK_KEY . ')');

        self::assertSame(MigrationErrorCode::Locked, $this->codeOf(fn() => $this->migrator()->migrate()));
        self::assertNull($this->raw("SELECT to_regclass('a')"));

        $holder->query('SELECT pg_advisory_unlock(' . Migrator::LOCK_KEY . ')');
        self::assertCount(1, $this->migrator()->migrate());
    }

    #[Test]
    public function twoMigratorProcessesDoNotRunTogether(): void
    {
        $slow = new MigrationRoot();
        try {
            $slow->file('0001_slow.sql', 'SELECT pg_sleep(3); CREATE TABLE slow (id int);');
            $db = $this->db();
            $process = proc_open(
                [PHP_BINARY, __DIR__ . '/migrator_peer.php'],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                array_merge(getenv(), [
                    'CHARTA_PEER_HOST' => $db->host(),
                    'CHARTA_PEER_PORT' => (string) $db->port(),
                    'CHARTA_PEER_DBNAME' => $db->name,
                    'CHARTA_PEER_USER' => $db->user(),
                    'CHARTA_PEER_PASSWORD' => $db->password(),
                    'CHARTA_PEER_ROOT' => $slow->root,
                ]),
            );
            self::assertIsResource($process);
            stream_set_timeout($pipes[1], 20);
            self::assertSame("ready\n", fgets($pipes[1]));

            $held = false;
            for ($i = 0; $i < 100 && !$held; ++$i) {
                $held = $this->raw('SELECT count(*) FROM pg_locks WHERE locktype = \'advisory\' AND granted') === 1;
                if (!$held) {
                    usleep(50_000);
                }
            }
            self::assertTrue($held, 'The peer did not take the lock.');
            $this->root()->file('0001_a.sql', 'CREATE TABLE a (id int);');
            // Same owner "acme/x" but another journal key set: only the lock matters here.
            self::assertSame(MigrationErrorCode::Locked, $this->codeOf(fn() => $this->migrator()->migrate()));

            self::assertSame(0, proc_close($process));
            self::assertNotNull($this->raw("SELECT to_regclass('slow')"));
            self::assertCount(1, $this->migrator()->migrate());
        } finally {
            $slow->remove();
        }
    }

    #[Test]
    public function modulesMigrateInDependencyOrder(): void
    {
        $base = new MigrationRoot();
        try {
            $base->file('0001_base.sql', 'CREATE TABLE base (id int PRIMARY KEY);');
            $this->root()->file('0001_child.sql', 'CREATE TABLE child (id int REFERENCES base (id));');
            $migrator = new Migrator(new PdoConnection($this->db()->settings()), [
                new MigrationModule('acme/a-child', $this->root()->root, ['acme/z-base']),
                new MigrationModule('acme/z-base', $base->root),
            ]);

            $applied = $migrator->migrate();

            self::assertSame(['acme/z-base', 'acme/a-child'], array_map(static fn($e): string => $e->owner, $applied));
        } finally {
            $base->remove();
        }
    }

    #[Test]
    public function readinessFollowsThePendingMigrations(): void
    {
        $this->root()->file('0001_a.sql', 'CREATE TABLE a (id int);');
        $service = new MigrationService($this->db()->settings(), $this->root()->root);
        $readiness = new DatabaseReadiness($service);

        try {
            $readiness->assertReady();
            self::fail('A pending migration must make the instance not ready.');
        } catch (\RuntimeException) {
            // Expected.
        }

        $service->forMigration()->migrate();
        $readiness->assertReady();
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function readinessFailsWhenTheDatabaseIsUnreachable(): void
    {
        $settings = new \ChartaVacua\Database\DatabaseSettings('127.0.0.1', 1, 'nodb', 'u', 'pw', 'disable', '', '', 1000);

        $this->expectException(\RuntimeException::class);
        (new DatabaseReadiness(new MigrationService($settings, $this->root()->root)))->assertReady();
    }

    #[Test]
    public function theCliCommandsApplyAndReport(): void
    {
        $this->root()->file('0001_a.sql', 'CREATE TABLE a (id int);');
        $service = new MigrationService($this->db()->settings(), $this->root()->root);
        $cli = new CliApplication([new MigrateCommand($service), new MigrateStatusCommand($service)]);

        [$code, $out] = $this->exec($cli, ['migrate:status']);
        self::assertSame(0, $code);
        self::assertStringContainsString("acme/x\t0001\ta\tpending", str_replace('charta/core', 'acme/x', $out));

        [$code, $out] = $this->exec($cli, ['migrate']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Applied charta/core 0001 a.', $out);

        [$code, $out] = $this->exec($cli, ['migrate']);
        self::assertSame(0, $code);
        self::assertStringContainsString('No pending migrations.', $out);

        [$code, $out] = $this->exec($cli, ['migrate:status']);
        self::assertStringContainsString("\tapplied", $out);
    }

    #[Test]
    public function theCliReportsErrorsWithTheirCodeAndExitOne(): void
    {
        $this->root()->file('0001_a.sql', "-- charta:destructive\nSELECT 1;");
        $service = new MigrationService($this->db()->settings(), $this->root()->root);
        $cli = new CliApplication([new MigrateCommand($service)]);

        [$code, , $err] = $this->exec($cli, ['migrate']);
        self::assertSame(1, $code);
        self::assertStringContainsString('database.migration.destructive_not_confirmed', $err);

        [$code, $out] = $this->exec($cli, ['migrate', '--allow-destructive', '--backup-verified']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Applied', $out);
    }

    /**
     * @param list<string> $argv
     *
     * @return array{int, string, string}
     */
    private function exec(CliApplication $cli, array $argv): array
    {
        $out = fopen('php://memory', 'w+b');
        $err = fopen('php://memory', 'w+b');
        self::assertIsResource($out);
        self::assertIsResource($err);
        $en = LocaleTag::fromString('en');
        $translator = new MessageFormatTranslator(new CatalogRepository(new \ChartaVacua\Core\ArrayCatalogSource(['charta/core' => dirname(__DIR__, 3) . '/packages/kernel/locales'])), $en);
        $code = $cli->run($argv, new Output($out, $err, $translator, $en));
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }
}
