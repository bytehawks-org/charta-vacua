<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Audit\AuditActor;
use ChartaVacua\Identity\Audit\AuditRecorder;
use ChartaVacua\Identity\Domain\Password\PasswordHasher;
use ChartaVacua\Identity\Domain\Password\PasswordPolicy;
use ChartaVacua\Identity\Domain\Session\IssuedSession;
use ChartaVacua\Identity\Domain\Session\SessionState;
use ChartaVacua\Identity\Domain\Throttle\ThrottleScope;
use ChartaVacua\Identity\Domain\User\User;
use ChartaVacua\Identity\Domain\User\UserId;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Identity\PasswordPolicyException;
use ChartaVacua\Identity\ThrottledException;

/**
 * A user changes the own password (ADR-025 section 3).
 *
 * The current password is checked first, under the account throttle (a stolen session must not be a
 * way to guess the password). Then the policy applies to the new password. In one transaction the hash is
 * stored, every other session of the user is deleted, and the current session is rotated: the caller gets
 * a new session and must send its cookie. A wrong current password gives `identity.password.current_invalid`,
 * not an authentication error, so a client does not read it as a lost login.
 */
final readonly class ChangePassword
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepositoryFactory $repositories,
        private PasswordPolicy $policy,
        private PasswordHasher $hasher,
        private ThrottleService $throttle,
        private SessionService $sessions,
        private \ChartaVacua\Kernel\Clock\Clock $clock,
        private AuditRecorder $audit,
    ) {}

    /**
     * @param Uuid $currentSession the session of the request; it is replaced
     *
     * @throws ThrottledException
     * @throws IdentityException `identity.auth.required` (the user is gone or disabled), `identity.password.current_invalid`
     * @throws PasswordPolicyException
     */
    public function execute(UserId $userId, Uuid $currentSession, #[\SensitiveParameter] string $currentPassword, #[\SensitiveParameter] string $newPassword): IssuedSession
    {
        $user = $this->transactions->run(fn(Connection $connection): ?User => $this->repositories->create($connection)->users->find($userId));
        $hash = $user?->passwordHash();
        if ($user === null || !$user->isActive() || $hash === null) {
            throw new IdentityException(IdentityErrorCode::AuthRequired, 'Authentication is required.');
        }

        $key = ThrottleService::accountKey($user->username->value);
        $wait = $this->throttle->retryAfter(ThrottleScope::Account, $key);
        if ($wait > 0) {
            throw new ThrottledException($wait);
        }
        if (strlen($currentPassword) > PasswordPolicy::MAX_BYTES || !$this->hasher->verify($currentPassword, $hash)) {
            $this->throttle->recordFailure(ThrottleScope::Account, $key);

            throw new IdentityException(IdentityErrorCode::PasswordCurrentInvalid, 'The current password is not correct.');
        }

        $violations = $this->policy->violations($newPassword, $user->username->value);
        if ($violations !== []) {
            throw new PasswordPolicyException($violations);
        }
        $newHash = $this->hasher->hash($newPassword);
        $now = $this->clock->now();

        $issued = $this->transactions->run(function (Connection $connection) use ($user, $currentSession, $newHash, $now): IssuedSession {
            $repositories = $this->repositories->create($connection);
            if (!$repositories->users->setPasswordHash($user->id, $newHash, $now)) {
                throw new IdentityException(IdentityErrorCode::AuthRequired, 'Authentication is required.');
            }
            $repositories->sessions->deleteByUserExcept($user->id, $currentSession);
            $this->audit->record($connection, AuditActor::user($user->id), 'identity.password.change', 'user', $user->id->toString());

            return $this->sessions->start($user->id, SessionState::Active, $currentSession);
        });
        $this->throttle->reset(ThrottleScope::Account, $key);

        return $issued;
    }
}
