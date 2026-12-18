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
use ChartaVacua\Identity\Domain\Session\SessionState;
use ChartaVacua\Identity\Domain\Throttle\ThrottleScope;
use ChartaVacua\Identity\Domain\User\User;
use ChartaVacua\Identity\Domain\User\Username;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Identity\ThrottledException;
use ChartaVacua\Kernel\Clock\Clock;

/**
 * Password login (ADR-025 sections 3 and 4).
 *
 * Order of work:
 *  1. Throttle check by account and by address, BEFORE any hashing. Over a limit: {@see ThrottledException}.
 *  2. Look the user up. An unknown, disabled or password-less user is checked against one extra Argon2id
 *     computation with the configured cost, so the time does not tell whether the account exists. (One
 *     `password_hash()` costs the same as one `password_verify()` for the same parameters; it needs no stored
 *     dummy hash and no extra cost on the first request of a process.)
 *  3. Any failure (wrong password, unknown, disabled, over-long input) counts against the account and the address
 *     and gives the same `identity.auth.invalid_credentials`.
 *  4. On success: rehash when the cost parameters changed, store the last login time, create a session (rotating the
 *     session that sent the request, if any), clear the account counter.
 *
 * A user with a confirmed TOTP enrolment gets a session in the `mfa_pending` state (five minutes, MFA step only) and
 * `mfaRequired` = true; {@see MfaService::completeLogin()} turns it into an active one. The password proof alone
 * never gives access to the API of such a user.
 */
final readonly class Login
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepositoryFactory $repositories,
        private PasswordHasher $hasher,
        private ThrottleService $throttle,
        private SessionService $sessions,
        private Clock $clock,
        private AuditRecorder $audit,
    ) {}

    /**
     * @param string $address the client address (see the address resolver); throttle key only
     * @param Uuid|null $replacesSession the session that carried the request, deleted when the login succeeds
     *
     * @throws ThrottledException
     * @throws IdentityException `identity.auth.invalid_credentials`
     */
    public function execute(string $username, #[\SensitiveParameter] string $password, string $address, ?Uuid $replacesSession = null): LoginResult
    {
        $accountKey = ThrottleService::accountKey($username);
        $wait = max(
            $this->throttle->retryAfter(ThrottleScope::Account, $accountKey),
            $this->throttle->retryAfter(ThrottleScope::Address, $address),
        );
        if ($wait > 0) {
            throw new ThrottledException($wait);
        }

        $user = null;
        try {
            $name = Username::of($username);
            $user = $this->transactions->run(fn(Connection $connection): ?User => $this->repositories->create($connection)->users->findByUsername($name));
        } catch (IdentityException) {
            // A malformed username matches no account. It follows the same path as an unknown one.
        }

        $verified = false;
        $hash = $user?->passwordHash();
        if ($user !== null && $user->isActive() && $hash !== null && strlen($password) <= PasswordPolicy::MAX_BYTES) {
            $verified = $this->hasher->verify($password, $hash);
        } else {
            // Same cost as a verification, so that the timing of an unknown account matches a known one.
            $this->hasher->hash(strlen($password) <= PasswordPolicy::MAX_BYTES ? $password : '');
        }

        if (!$verified) {
            $this->throttle->recordFailure(ThrottleScope::Account, $accountKey);
            $this->throttle->recordFailure(ThrottleScope::Address, $address);
            if ($user !== null) {
                // A failure for an existing account is audited with that account as actor. An unknown name is not: it has no actor.
                $this->audit->failed(AuditActor::user($user->id), 'identity.auth.login', 'user', $user->id->toString());
            }

            throw new IdentityException(IdentityErrorCode::AuthInvalidCredentials, 'The credentials are not valid.');
        }

        $now = $this->clock->now();
        $newHash = $this->hasher->needsRehash($hash) ? $this->hasher->hash($password) : null;
        $outcome = $this->transactions->run(function (Connection $connection) use ($user, $now, $newHash, $replacesSession): array {
            $this->repositories->create($connection)->users->recordLogin($user->id, $now, $newHash);

            $mfa = $this->repositories->create($connection)->totp->find($user->id)?->isConfirmed() === true;

            $this->audit->record($connection, AuditActor::user($user->id), 'identity.auth.login', 'user', $user->id->toString(), details: ['mfaRequired' => $mfa]);

            return [$this->sessions->start($user->id, $mfa ? SessionState::MfaPending : SessionState::Active, $replacesSession), $mfa];
        });
        [$issued, $mfaRequired] = $outcome;
        $this->throttle->reset(ThrottleScope::Account, $accountKey);

        return new LoginResult($user, $issued, $mfaRequired);
    }
}
