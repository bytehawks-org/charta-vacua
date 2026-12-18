<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Identity\Domain\Password\PasswordHasher;
use ChartaVacua\Identity\Domain\Password\PasswordPolicy;
use ChartaVacua\Identity\Domain\User\Username;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Identity\PasswordPolicyException;
use ChartaVacua\Kernel\Clock\Clock;

/**
 * Sets the password of a user directly (administrator or CLI). It revokes
 * the credentials of the user through the {@see CredentialRevoker}, because
 * a password change must end the old sessions.
 */
final readonly class SetPassword
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepositoryFactory $repositories,
        private PasswordPolicy $policy,
        private PasswordHasher $hasher,
        private CredentialRevoker $revoker,
        private Clock $clock,
    ) {}

    /**
     * @throws IdentityException `identity.user.not_found`
     * @throws PasswordPolicyException when the password breaks the policy
     */
    public function execute(string $username, #[\SensitiveParameter] string $password): void
    {
        $name = Username::of($username);
        $violations = $this->policy->violations($password, $name->value);
        if ($violations !== []) {
            throw new PasswordPolicyException($violations);
        }
        $hash = $this->hasher->hash($password);
        $now = $this->clock->now();

        $this->transactions->run(function (Connection $connection) use ($name, $hash, $now): void {
            $users = $this->repositories->create($connection)->users;
            $user = $users->findByUsername($name) ?? throw new IdentityException(IdentityErrorCode::UserNotFound, 'The user does not exist.');
            $users->setPasswordHash($user->id, $hash, $now);
            $this->revoker->revokeSessions($connection, $user->id);
        });
    }
}
