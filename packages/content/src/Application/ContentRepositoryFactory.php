<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Database\Connection;

/**
 * Builds the repositories on the connection a use case gets from
 * {@see \ChartaVacua\Database\TransactionManager::run()}. This keeps the
 * transaction in the use case and the SQL in the infrastructure layer.
 */
interface ContentRepositoryFactory
{
    public function create(Connection $connection): ContentRepositories;
}
