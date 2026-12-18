<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Identity\Domain\User\UserId;

/**
 * Default revoker: there are no sessions or tokens to revoke yet.
 */
final class NoopCredentialRevoker implements CredentialRevoker
{
    public function revokeAll(Connection $connection, UserId $userId): void {}

    public function revokeSessions(Connection $connection, UserId $userId): void {}
}
