<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;

/**
 * Builds the repositories on the connection a use case gets from
 * {@see \ChartaVacua\Database\TransactionManager::run()}. The transaction
 * stays in the use case and the SQL in the infrastructure layer.
 */
interface IdentityRepositoryFactory
{
    public function create(Connection $connection): IdentityRepositories;
}
