<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Identity\Audit\AuditActor;
use ChartaVacua\Identity\Audit\AuditRecorder;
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
        private AuditRecorder $audit,
    ) {}

    /**
     * @param AuditActor|null $actor who disables the user; null is the operator
     *
     * @throws IdentityException `identity.user.not_found`, `identity.role.last_admin` (the user is the last active administrator)
     */
    public function execute(string $username, ?AuditActor $actor = null): void
    {
        $name = Username::of($username);
        $now = $this->clock->now();

        $this->transactions->run(function (Connection $connection) use ($name, $now, $actor): void {
            $repositories = $this->repositories->create($connection);
            $users = $repositories->users;
            $user = $users->findByUsername($name) ?? throw new IdentityException(IdentityErrorCode::UserNotFound, 'The user does not exist.');
            if ($user->isActive()) {
                LastAdminGuard::assertMayLoseAdmin($repositories, $user->id);
            }
            $users->disable($user->id, $now);
            $this->revoker->revokeAll($connection, $user->id);
            $this->audit->record($connection, $actor ?? AuditActor::cli(), 'identity.user.disable', 'user', $user->id->toString());
        });
    }
}
