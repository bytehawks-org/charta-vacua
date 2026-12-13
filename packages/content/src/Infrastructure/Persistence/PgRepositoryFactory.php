<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Infrastructure\Persistence;

use ChartaVacua\Content\Application\ContentRepositories;
use ChartaVacua\Content\Application\ContentRepositoryFactory;
use ChartaVacua\Database\Connection;

/**
 * Builds the PostgreSQL repositories on the connection of a transaction.
 */
final class PgRepositoryFactory implements ContentRepositoryFactory
{
    public function create(Connection $connection): ContentRepositories
    {
        return new ContentRepositories(new PgItemRepository($connection), new PgRevisionRepository($connection));
    }
}
