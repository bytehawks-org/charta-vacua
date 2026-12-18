<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Infrastructure\Persistence;

use ChartaVacua\Database\Connection;
use ChartaVacua\Identity\Application\IdentityRepositories;
use ChartaVacua\Identity\Application\IdentityRepositoryFactory;

/**
 * Builds the PostgreSQL repositories on the connection of a transaction.
 */
final class PgRepositoryFactory implements IdentityRepositoryFactory
{
    public function create(Connection $connection): IdentityRepositories
    {
        return new IdentityRepositories(new PgUserRepository($connection), new PgPasswordResetRepository($connection), new PgSessionRepository($connection), new PgThrottleRepository($connection), new PgAccessTokenRepository($connection), new PgTotpRepository($connection), new PgRecoveryCodeRepository($connection), new PgRoleRepository($connection));
    }
}
