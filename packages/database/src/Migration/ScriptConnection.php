<?php

declare(strict_types=1);

namespace ChartaVacua\Database\Migration;

use ChartaVacua\Database\DatabaseException;
use ChartaVacua\Database\TransactionalConnection;

/**
 * A connection that can send a whole SQL file in one call (simple query
 * protocol, several statements allowed). Only the migrator uses it: values
 * cannot be bound in a script, so the SQL must be a reviewed migration file.
 */
interface ScriptConnection extends TransactionalConnection
{
    /**
     * Sends the script as it is. Inside a transaction it runs in that transaction.
     *
     * @throws DatabaseException
     */
    public function executeScript(#[\SensitiveParameter] string $sql): void;
}
