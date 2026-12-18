<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Identity\Domain\User\UserId;

/**
 * Sessions-only revoker (superseded in the module by {@see StoredCredentialRevoker}, which also revokes tokens). Ends every session of a user on the connection of the calling transaction, so the
 * revocation commits or rolls back with the change that caused it (disable, password set, reset redeemed).
 */
final readonly class SessionCredentialRevoker implements CredentialRevoker
{
    public function __construct(private IdentityRepositoryFactory $repositories) {}

    public function revokeAll(Connection $connection, UserId $userId): void
    {
        $this->revokeSessions($connection, $userId);
    }

    public function revokeSessions(Connection $connection, UserId $userId): void
    {
        $this->repositories->create($connection)->sessions->deleteByUser($userId);
    }
}
