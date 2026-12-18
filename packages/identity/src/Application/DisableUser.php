<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Identity\Domain\User\Username;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Kernel\Clock\Clock;

/**
 * Disables a user and revokes the credentials of the user (sessions and
 * tokens, through the {@see CredentialRevoker}) in the same transaction.
 * Disabling a disabled user is a no-op that still revokes.
 */
final readonly class DisableUser
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepositoryFactory $repositories,
        private CredentialRevoker $revoker,
        private Clock $clock,
    ) {}

    /**
     * @throws IdentityException `identity.user.not_found`
     */
    public function execute(string $username): void
    {
        $name = Username::of($username);
        $now = $this->clock->now();

        $this->transactions->run(function (Connection $connection) use ($name, $now): void {
            $users = $this->repositories->create($connection)->users;
            $user = $users->findByUsername($name) ?? throw new IdentityException(IdentityErrorCode::UserNotFound, 'The user does not exist.');
            $users->disable($user->id, $now);
            $this->revoker->revokeAll($connection, $user->id);
        });
    }
}
