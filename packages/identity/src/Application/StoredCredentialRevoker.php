<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Identity\Domain\User\UserId;
use ChartaVacua\Kernel\Clock\Clock;

/**
 * Revokes credentials in the database, on the connection of the calling transaction: sessions are deleted,
 * tokens get `revoked_at` (the row stays for audit).
 */
final readonly class StoredCredentialRevoker implements CredentialRevoker
{
    public function __construct(private IdentityRepositoryFactory $repositories, private Clock $clock) {}

    public function revokeAll(Connection $connection, UserId $userId): void
    {
        $repositories = $this->repositories->create($connection);
        $repositories->sessions->deleteByUser($userId);
        $repositories->tokens->revokeAllByUser($userId, $this->clock->now());
    }

    public function revokeSessions(Connection $connection, UserId $userId): void
    {
        $this->repositories->create($connection)->sessions->deleteByUser($userId);
    }
}
