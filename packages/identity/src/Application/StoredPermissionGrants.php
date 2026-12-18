<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Identity\Authz\PermissionGrants;
use ChartaVacua\Identity\Domain\User\UserId;

/**
 * Reads the permissions of the roles of a user from the database.
 *
 * It joins an active transaction of the caller, so a use case may authorize inside its own transaction.
 */
final readonly class StoredPermissionGrants implements PermissionGrants
{
    public function __construct(private TransactionManager $transactions, private IdentityRepositoryFactory $repositories) {}

    public function permissionsOf(UserId $userId): array
    {
        return $this->transactions->run(fn(Connection $connection): array => $this->repositories->create($connection)->roles->permissionsOf($userId));
    }
}
