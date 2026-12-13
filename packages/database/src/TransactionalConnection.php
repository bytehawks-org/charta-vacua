<?php

declare(strict_types=1);

namespace ChartaVacua\Database;

/**
 * A {@see Connection} that also exposes transaction control.
 *
 * Only {@see TransactionManager} uses these methods. Modules receive the plain
 * {@see Connection} inside a transaction callback.
 */
interface TransactionalConnection extends Connection
{
    /** @throws DatabaseException */
    public function begin(): void;

    /** @throws DatabaseException a connection failure (SQLSTATE class 08) leaves the outcome unknown */
    public function commit(): void;

    /** @throws DatabaseException */
    public function rollBack(): void;

    /** Tells whether a transaction is open. Never opens a connection. */
    public function inTransaction(): bool;
}
