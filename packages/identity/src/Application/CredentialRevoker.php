<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Identity\Domain\User\UserId;

/**
 * Extension point for credential revocation (ADR-025 sections 2, 3 and 5).
 *
 * Two levels, as the ADR defines them:
 *  - {@see self::revokeAll()}: sessions AND personal access tokens. Used when a user is disabled.
 *  - {@see self::revokeSessions()}: sessions only. Used when a password is set by an administrator, changed or
 *    reset: tokens stay valid on purpose, because a token is a separate credential of a script.
 *
 * Both run inside the transaction of the use case, on its connection, so the revocation commits or rolls
 * back together with the change that caused it. The module wires {@see StoredCredentialRevoker}.
 * {@see NoopCredentialRevoker} remains for tests that need no revocation.
 */
interface CredentialRevoker
{
    /** Ends the sessions and revokes the tokens of the user. */
    public function revokeAll(Connection $connection, UserId $userId): void;

    /** Ends the sessions of the user; tokens stay valid. */
    public function revokeSessions(Connection $connection, UserId $userId): void;
}
