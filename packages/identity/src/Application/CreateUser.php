<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Identity\Domain\Password\PasswordHasher;
use ChartaVacua\Identity\Domain\Password\PasswordPolicy;
use ChartaVacua\Identity\Domain\User\Email;
use ChartaVacua\Identity\Domain\User\User;
use ChartaVacua\Identity\Domain\User\UserId;
use ChartaVacua\Identity\Domain\User\Username;
use ChartaVacua\Identity\Domain\User\UserStatus;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Identity\PasswordPolicyException;
use ChartaVacua\Kernel\Clock\Clock;

/**
 * Creates an active user, with a password or without a usable one (the
 * operator then issues a reset token). There is no default account (ADR-025 section 2).
 */
final readonly class CreateUser
{
    private const int DISPLAY_NAME_MAX = 200;

    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepositoryFactory $repositories,
        private PasswordPolicy $policy,
        private PasswordHasher $hasher,
        private Clock $clock,
    ) {}

    /**
     * @param string|null $displayName defaults to the username
     * @param string|null $password initial password; null creates a user without a usable password
     *
     * @throws IdentityException invalid input, `identity.user.username_taken`, `identity.user.email_taken`
     * @throws PasswordPolicyException when the password breaks the policy
     */
    public function execute(string $username, ?string $email = null, ?string $displayName = null, #[\SensitiveParameter] ?string $password = null): User
    {
        $name = Username::of($username);
        $address = $email === null ? null : Email::of($email);
        $display = $displayName === null ? $name->value : trim($displayName);
        if ($display === '' || !mb_check_encoding($display, 'UTF-8') || mb_strlen($display, 'UTF-8') > self::DISPLAY_NAME_MAX || preg_match('/[\x00-\x1F\x7F]/', $display) === 1) {
            throw new IdentityException(IdentityErrorCode::UserInvalidDisplayName, 'The display name is not valid.');
        }

        $hash = null;
        if ($password !== null) {
            $violations = $this->policy->violations($password, $name->value);
            if ($violations !== []) {
                throw new PasswordPolicyException($violations);
            }
            $hash = $this->hasher->hash($password);
        }

        $now = $this->clock->now();
        $user = new User(UserId::generate(), $name, $address, $display, UserStatus::Active, $hash, $hash === null ? null : $now, $now, $now, null);
        $this->transactions->run(fn(Connection $connection) => $this->repositories->create($connection)->users->insert($user));

        return $user;
    }
}
