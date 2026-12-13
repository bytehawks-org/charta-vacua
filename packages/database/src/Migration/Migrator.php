<?php

declare(strict_types=1);

namespace ChartaVacua\Database\Migration;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\DatabaseException;
use ChartaVacua\Database\MigrationErrorCode;
use ChartaVacua\Database\MigrationException;
use ChartaVacua\Database\TransactionManager;

/**
 * SQL file migrator (ADR-023 section 6, ADR-004).
 *
 * `migrate()` runs on one session, under a session-level advisory lock. It
 * validates the whole plan before it changes anything (file names, gaps,
 * checksums of applied files, interrupted steps, destructive files), then
 * applies the pending files module by module in dependency order, then by
 * version.
 *
 * Transactions: a normal file runs in one transaction together with its
 * journal row, so it is applied completely or not at all. A file with
 * `-- charta:no-transaction` runs in autocommit: the journal row `started` is
 * committed first, `succeeded` after the file. A crash in between leaves
 * `started`, which blocks later runs until `--retry-interrupted`. A failed
 * no-transaction statement is marked `failed` (PostgreSQL rolled the single
 * statement back) and is retried by the next run without a flag.
 *
 * There is no down migration: the recovery from a destructive step is a restore.
 * The status and readiness reads take no lock and change nothing.
 */
final class Migrator
{
    public const string JOURNAL_TABLE = 'cv_core_migration';

    /** Fixed advisory lock key. All migrators of one database use the same key. */
    public const int LOCK_KEY = 7_421_900_100_004;

    private readonly TransactionManager $transactions;

    /**
     * @param list<MigrationModule> $modules modules in any order; they are sorted by {@see MigrationOrder}
     */
    public function __construct(
        private readonly ScriptConnection $connection,
        private readonly array $modules,
        private readonly MigrationDiscovery $discovery = new MigrationDiscovery(),
    ) {
        $this->transactions = new TransactionManager($connection);
    }

    /**
     * The state of every migration file. Read only: no lock, no journal creation.
     *
     * @return list<MigrationStatusEntry>
     *
     * @throws MigrationException for invalid files (name, gap, directive) or a journal row without file
     * @throws DatabaseException
     */
    public function status(): array
    {
        return array_map(static fn(array $step): MigrationStatusEntry => $step['entry'], $this->plan());
    }

    /**
     * True when every file is applied with a matching checksum. For `/readyz`.
     *
     * @throws MigrationException
     * @throws DatabaseException
     */
    public function isUpToDate(): bool
    {
        foreach ($this->status() as $entry) {
            if ($entry->state !== MigrationState::Applied) {
                return false;
            }
        }

        return true;
    }

    /**
     * Applies the pending migrations.
     *
     * @return list<MigrationStatusEntry> the migrations applied by this run (state is always Applied)
     *
     * @throws MigrationException locked, plan errors, a failed step
     * @throws DatabaseException journal or connection failures
     */
    public function migrate(MigrationOptions $options = new MigrationOptions()): array
    {
        $this->acquireLock();
        try {
            $this->connection->execute(sprintf(
                'CREATE TABLE IF NOT EXISTS %s ('
                . 'owner text NOT NULL, version integer NOT NULL, name text NOT NULL, checksum text NOT NULL, '
                . "status text NOT NULL CHECK (status IN ('started', 'succeeded', 'failed')), "
                . 'started_at timestamptz NOT NULL, finished_at timestamptz, PRIMARY KEY (owner, version))',
                self::JOURNAL_TABLE,
            ));

            $pending = [];
            foreach ($this->plan() as $step) {
                $state = $step['entry']->state;
                if ($state === MigrationState::ChecksumMismatch) {
                    throw new MigrationException(MigrationErrorCode::ChecksumMismatch, 'An applied migration file changed.', ['owner' => $step['entry']->owner, 'version' => $step['entry']->version]);
                }
                if ($state === MigrationState::Interrupted && !$options->retryInterrupted) {
                    throw new MigrationException(MigrationErrorCode::Interrupted, 'A no-transaction migration step was interrupted.', ['owner' => $step['entry']->owner, 'version' => $step['entry']->version]);
                }
                if ($state !== MigrationState::Applied) {
                    $pending[] = $step['file'];
                }
            }
            foreach ($pending as $file) {
                if ($file->destructive && !$options->destructiveConfirmed()) {
                    throw new MigrationException(MigrationErrorCode::DestructiveNotConfirmed, 'A destructive migration needs --allow-destructive and --backup-verified.', ['owner' => $file->owner, 'version' => $file->version]);
                }
            }

            $applied = [];
            foreach ($pending as $file) {
                $this->apply($file);
                $applied[] = new MigrationStatusEntry($file->owner, $file->version, $file->name, MigrationState::Applied, $file->destructive, $file->noTransaction);
            }

            return $applied;
        } finally {
            $this->releaseLock();
        }
    }

    /**
     * Compares the files with the journal.
     *
     * @return list<array{entry: MigrationStatusEntry, file: MigrationFile}>
     */
    private function plan(): array
    {
        $files = [];
        foreach (MigrationOrder::sort($this->modules) as $module) {
            array_push($files, ...$this->discovery->discover($module));
        }
        $journal = $this->journal();

        $steps = [];
        $known = [];
        foreach ($files as $file) {
            $known[$file->owner . '#' . $file->version] = true;
            $row = $journal[$file->owner . '#' . $file->version] ?? null;
            $state = match (true) {
                $row === null || $row['status'] === 'failed' => MigrationState::Pending,
                $row['checksum'] !== $file->checksum => MigrationState::ChecksumMismatch,
                $row['status'] === 'started' => MigrationState::Interrupted,
                default => MigrationState::Applied,
            };
            $steps[] = [
                'entry' => new MigrationStatusEntry($file->owner, $file->version, $file->name, $state, $file->destructive, $file->noTransaction),
                'file' => $file,
            ];
        }
        $owners = array_map(static fn(MigrationModule $m): string => $m->id, $this->modules);
        foreach ($journal as $key => $row) {
            // Rows of modules outside this run (for example a disabled extension) are not judged here.
            if (!isset($known[$key]) && $row['status'] === 'succeeded' && in_array($row['owner'], $owners, true)) {
                throw new MigrationException(MigrationErrorCode::FileMissing, 'An applied migration has no file.', ['owner' => $row['owner'], 'version' => $row['version']]);
            }
        }

        return $steps;
    }

    /**
     * @return array<string, array{owner: string, version: int, checksum: string, status: string}>
     */
    private function journal(): array
    {
        $exists = $this->connection->fetchOne('SELECT to_regclass(:name) IS NOT NULL AS present', ['name' => self::JOURNAL_TABLE]);
        if (($exists['present'] ?? false) !== true) {
            return [];
        }
        $rows = [];
        foreach ($this->connection->fetchAll('SELECT owner, version, checksum, status FROM ' . self::JOURNAL_TABLE . ' ORDER BY owner, version') as $row) {
            $owner = (string) $row['owner'];
            $version = (int) $row['version'];
            $rows[$owner . '#' . $version] = ['owner' => $owner, 'version' => $version, 'checksum' => (string) $row['checksum'], 'status' => (string) $row['status']];
        }

        return $rows;
    }

    /**
     * @throws MigrationException with the owner and version of the file, and the SQLSTATE when the database gave one
     */
    private function apply(MigrationFile $file): void
    {
        $params = ['owner' => $file->owner, 'version' => $file->version, 'name' => $file->name, 'checksum' => $file->checksum];
        $upsert = static fn(string $status, string $finished): string => 'INSERT INTO ' . self::JOURNAL_TABLE . ' (owner, version, name, checksum, status, started_at, finished_at) '
            . "VALUES (:owner, :version, :name, :checksum, '" . $status . "', clock_timestamp(), " . $finished . ') '
            . 'ON CONFLICT (owner, version) DO UPDATE SET name = EXCLUDED.name, checksum = EXCLUDED.checksum, '
            . 'status = EXCLUDED.status, started_at = EXCLUDED.started_at, finished_at = EXCLUDED.finished_at';

        try {
            if (!$file->noTransaction) {
                $this->transactions->run(function (Connection $c) use ($file, $params, $upsert): void {
                    $this->connection->executeScript($file->sql);
                    $c->execute($upsert('succeeded', 'clock_timestamp()'), $params);
                });

                return;
            }

            $this->connection->execute($upsert('started', 'NULL'), $params);
        } catch (DatabaseException $e) {
            throw $this->stepFailed($file, $e);
        }

        try {
            $this->connection->executeScript($file->sql);
            $this->connection->execute(
                'UPDATE ' . self::JOURNAL_TABLE . " SET status = 'succeeded', finished_at = clock_timestamp() WHERE owner = :owner AND version = :version",
                ['owner' => $file->owner, 'version' => $file->version],
            );
        } catch (DatabaseException $e) {
            $this->markFailed($file);

            throw $this->stepFailed($file, $e);
        }
    }

    private function markFailed(MigrationFile $file): void
    {
        try {
            $this->connection->execute(
                'UPDATE ' . self::JOURNAL_TABLE . " SET status = 'failed', finished_at = clock_timestamp() WHERE owner = :owner AND version = :version",
                ['owner' => $file->owner, 'version' => $file->version],
            );
        } catch (DatabaseException) {
            // The row stays "started": the safe state, resolved with --retry-interrupted.
        }
    }

    private function stepFailed(MigrationFile $file, DatabaseException $e): MigrationException
    {
        return new MigrationException(
            MigrationErrorCode::StepFailed,
            'A migration step failed.',
            ['owner' => $file->owner, 'version' => $file->version, 'sqlstate' => $e->sqlState],
        );
    }

    /**
     * @throws MigrationException when another migrator holds the lock
     */
    private function acquireLock(): void
    {
        $row = $this->connection->fetchOne('SELECT pg_try_advisory_lock(:key) AS locked', ['key' => self::LOCK_KEY]);
        if (($row['locked'] ?? false) !== true) {
            throw new MigrationException(MigrationErrorCode::Locked, 'Another migrator is running.');
        }
    }

    private function releaseLock(): void
    {
        try {
            $this->connection->fetchOne('SELECT pg_advisory_unlock(:key) AS released', ['key' => self::LOCK_KEY]);
        } catch (DatabaseException) {
            // The lock belongs to the session and goes away when it closes.
        }
    }
}
