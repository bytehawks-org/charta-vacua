<?php

declare(strict_types=1);

namespace ChartaVacua\Database;

/**
 * Transaction boundaries for use cases (ADR-004, ADR-023 section 4).
 *
 * - {@see self::run()} opens a transaction, commits on success and rolls back
 *   on any throwable. Inside an active transaction it joins it: the outermost
 *   call owns commit and rollback. There are no savepoints in M1.
 * - {@see self::runWithRetry()} repeats the whole unit on SQLSTATE 40001 and
 *   40P01 only, with the backoff of {@see RetryPolicy}. It refuses to start
 *   inside a transaction (`database.transaction.already_active`), because a
 *   retry cannot undo the work of the outer transaction.
 * - A connection failure (SQLSTATE class 08) during COMMIT throws
 *   `database.transaction.outcome_unknown` and is never retried: the commit may
 *   have succeeded.
 *
 * The callback must not cause external side effects (mail, HTTP, files): it can
 * run more than once. The isolation level is the server default; a callback
 * that needs another level runs `SET TRANSACTION ISOLATION LEVEL ...` as its
 * first statement.
 */
final class TransactionManager
{
    /** @var \Closure(int): void */
    private readonly \Closure $sleep;

    /** @var \Closure(int, int): int */
    private readonly \Closure $random;

    /**
     * @param (\Closure(int): void)|null $sleep waits for the given microseconds; null uses `usleep`
     * @param (\Closure(int, int): int)|null $random returns an integer between min and max, both inclusive; null uses `random_int`
     */
    public function __construct(
        private readonly TransactionalConnection $connection,
        ?\Closure $sleep = null,
        ?\Closure $random = null,
    ) {
        $this->sleep = $sleep ?? static function (int $microseconds): void {
            usleep($microseconds);
        };
        $this->random = $random ?? static fn(int $min, int $max): int => random_int($min, $max);
    }

    /**
     * @template T
     *
     * @param \Closure(Connection): T $work
     *
     * @return T the result of the callback
     *
     * @throws DatabaseException on a database failure
     * @throws \Throwable any other throwable of the callback passes through after a rollback
     */
    public function run(\Closure $work): mixed
    {
        if ($this->connection->inTransaction()) {
            return $work($this->connection);
        }

        return $this->once($work);
    }

    /**
     * @template T
     *
     * @param \Closure(Connection): T $work
     *
     * @return T the result of the callback
     *
     * @throws DatabaseException `database.transaction.already_active` inside a transaction; the last failure when the attempts run out
     * @throws \Throwable any non-retryable throwable of the callback passes through after a rollback
     */
    public function runWithRetry(\Closure $work, RetryPolicy $policy = new RetryPolicy()): mixed
    {
        if ($this->connection->inTransaction()) {
            throw new DatabaseException(DatabaseErrorCode::TransactionAlreadyActive, 'A retrying unit of work cannot start inside a transaction.');
        }

        for ($attempt = 1;; ++$attempt) {
            try {
                return $this->once($work);
            } catch (DatabaseException $e) {
                if (!$e->isRetryable() || $attempt >= $policy->maxAttempts) {
                    throw $e;
                }
                $ceiling = $policy->delayCeilingMs($attempt);
                ($this->sleep)(($this->random)(0, $ceiling) * 1000);
            }
        }
    }

    /**
     * One attempt: begin, callback, commit; rollback on any failure.
     *
     * @template T
     *
     * @param \Closure(Connection): T $work
     *
     * @return T
     */
    private function once(\Closure $work): mixed
    {
        $this->connection->begin();
        try {
            $result = $work($this->connection);
        } catch (\Throwable $e) {
            $this->rollBackQuietly();

            throw $e;
        }

        try {
            $this->connection->commit();
        } catch (DatabaseException $e) {
            if ($e->isConnectionFailure()) {
                throw new DatabaseException(DatabaseErrorCode::TransactionOutcomeUnknown, 'The connection failed during COMMIT: the outcome is unknown.', $e->sqlState);
            }
            $this->rollBackQuietly();

            throw $e;
        }

        return $result;
    }

    /**
     * Rolls back and keeps the original failure: a broken connection cannot roll back,
     * and the server aborts the transaction when the session ends.
     */
    private function rollBackQuietly(): void
    {
        try {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
        } catch (DatabaseException) {
            // Intentionally ignored, see the method comment.
        }
    }
}
