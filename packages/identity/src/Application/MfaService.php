<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Audit\AuditActor;
use ChartaVacua\Identity\Audit\AuditRecorder;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Domain\Mfa\RecoveryCodes;
use ChartaVacua\Identity\Domain\Mfa\TotpCodeChecker;
use ChartaVacua\Identity\Domain\Mfa\TotpSecretCipher;
use ChartaVacua\Identity\Domain\Password\PasswordHasher;
use ChartaVacua\Identity\Domain\Session\IssuedSession;
use ChartaVacua\Identity\Domain\Session\SessionState;
use ChartaVacua\Identity\Domain\Throttle\ThrottleScope;
use ChartaVacua\Identity\Domain\User\UserId;
use ChartaVacua\Identity\Domain\User\Username;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Identity\ThrottledException;
use ChartaVacua\Kernel\Clock\Clock;

/**
 * TOTP multi-factor authentication (ADR-025 section 6): enrolment, the second step of login, disabling,
 * recovery codes and the operator reset.
 *
 * Rules:
 *  - Enrolment, confirmation, disabling and new recovery codes need the "recent authentication" rule
 *    ({@see RecentAuthentication}): a browser session that proved the password in the last 10 minutes.
 *  - Every check of a second factor (login step, confirmation, disabling, new recovery codes) is counted by the
 *    throttle scope `mfa` of the account (same limits as the login). The limit is checked first, a failure is
 *    counted after the work rolled back, and a success clears the counter.
 *  - A TOTP code is accepted for a time step greater than the last accepted one only; the step is stored with one
 *    conditional UPDATE in the same transaction as the work that the code allows, so two parallel requests with one
 *    code cannot both pass, and a failed step does not burn a code.
 *  - A recovery code is checked against the password hashes of the unused codes and marked used with a conditional
 *    UPDATE, so it works once. A recovery code never needs the TOTP secret, so it still works when the secret is unreadable.
 *  - Secrets, codes and recovery codes never appear in an exception, a context or a log line.
 */
final readonly class MfaService
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepositoryFactory $repositories,
        private RecentAuthentication $recent,
        private ThrottleService $throttle,
        private TotpSecretCipher $cipher,
        private TotpCodeChecker $checker,
        private PasswordHasher $hasher,
        private SessionService $sessions,
        private CredentialRevoker $revoker,
        private Clock $clock,
        private string $issuer,
        private AuditRecorder $audit,
    ) {}

    /** True when the user has a confirmed TOTP enrolment. */
    public function isEnabled(UserId $userId): bool
    {
        return $this->transactions->run(fn(Connection $connection): bool => $this->repositories->create($connection)->totp->find($userId)?->isConfirmed() === true);
    }

    /**
     * Starts an enrolment (or restarts a pending one with a new secret). The enrolment is pending until {@see self::confirm()}.
     *
     * @throws IdentityException `identity.auth.reauthentication_required`, `identity.mfa.already_enabled`
     */
    public function beginEnrolment(Principal $principal): TotpEnrolmentStart
    {
        $this->recent->assert($principal);
        $secret = $this->checker->newSecret();
        $stored = $this->cipher->encrypt($secret);
        $now = $this->clock->now();

        $started = $this->transactions->run(fn(Connection $connection): bool => $this->repositories->create($connection)->totp->startPending($principal->userId, $stored, TotpSecretCipher::KEY_ID, $now));
        if (!$started) {
            throw new IdentityException(IdentityErrorCode::MfaAlreadyEnabled, 'Multi-factor authentication is already enabled.');
        }

        return new TotpEnrolmentStart($secret, $this->checker->provisioningUri($secret, $principal->username, $this->issuer));
    }

    /**
     * Confirms the pending enrolment with a code from the authenticator app, and issues the recovery codes.
     *
     * @return list<string> the recovery codes as shown to the user (`xxxxx-xxxxx`); they cannot be read again
     *
     * @throws ThrottledException
     * @throws IdentityException `identity.auth.reauthentication_required`, `identity.mfa.not_enrolled`, `identity.mfa.already_enabled`, `identity.mfa.invalid_code`, `identity.mfa.secret_unreadable`
     */
    public function confirm(Principal $principal, #[\SensitiveParameter] string $code): array
    {
        $this->recent->assert($principal);
        $key = $this->throttleKey($principal);
        $this->assertNotThrottled($key);
        $now = $this->clock->now();

        $codes = $this->transactions->run(function (Connection $connection) use ($principal, $code, $now): ?array {
            $repositories = $this->repositories->create($connection);
            $enrolment = $repositories->totp->findForUpdate($principal->userId)
                ?? throw new IdentityException(IdentityErrorCode::MfaNotEnrolled, 'No enrolment is pending.');
            if ($enrolment->isConfirmed()) {
                throw new IdentityException(IdentityErrorCode::MfaAlreadyEnabled, 'Multi-factor authentication is already enabled.');
            }
            $step = $this->checker->matchStep($this->cipher->decrypt($enrolment->keyId, $enrolment->ciphertext), $code, $now);
            if ($step === null || !$repositories->totp->confirm($principal->userId, $now, $step)) {
                return null;
            }

            $this->audit->record($connection, AuditActor::fromPrincipal($principal), 'identity.mfa.enable', 'user', $principal->userId->toString());

            return $this->storeNewRecoveryCodes($repositories, $principal->userId, $now);
        });

        return $this->finish($principal, $key, 'code', $codes);
    }

    /**
     * Turns multi-factor authentication off after a valid TOTP or recovery code. The secret and every recovery code are deleted.
     *
     * @throws ThrottledException
     * @throws IdentityException `identity.auth.reauthentication_required`, `identity.mfa.not_enrolled`, `identity.mfa.invalid_code`, `identity.mfa.secret_unreadable`
     */
    public function disable(Principal $principal, #[\SensitiveParameter] ?string $code, #[\SensitiveParameter] ?string $recoveryCode): void
    {
        $this->recent->assert($principal);
        $this->withFactor($principal, $code, $recoveryCode, true, 'identity.mfa.disable', function (IdentityRepositories $repositories) use ($principal): bool {
            $repositories->recoveryCodes->deleteByUser($principal->userId);
            $repositories->totp->delete($principal->userId);

            return true;
        });
    }

    /**
     * Replaces the recovery codes after a valid TOTP or recovery code. The old codes are deleted.
     *
     * @return list<string> the new codes as shown to the user (`xxxxx-xxxxx`)
     *
     * @throws ThrottledException
     * @throws IdentityException `identity.auth.reauthentication_required`, `identity.mfa.not_enrolled`, `identity.mfa.invalid_code`, `identity.mfa.secret_unreadable`
     */
    public function regenerateRecoveryCodes(Principal $principal, #[\SensitiveParameter] ?string $code, #[\SensitiveParameter] ?string $recoveryCode): array
    {
        $this->recent->assert($principal);
        $now = $this->clock->now();

        return $this->withFactor($principal, $code, $recoveryCode, true, 'identity.mfa.recovery_regenerate', fn(IdentityRepositories $repositories): array => $this->storeNewRecoveryCodes($repositories, $principal->userId, $now));
    }

    /**
     * The second step of login: a valid TOTP or recovery code turns the `mfa_pending` session into a new active one
     * (the old session is deleted, the new one has a new token and `authenticated_at` = now).
     *
     * @throws ThrottledException
     * @throws IdentityException `identity.mfa.not_pending`, `identity.mfa.invalid_code`, `identity.mfa.secret_unreadable`
     */
    public function completeLogin(Principal $principal, #[\SensitiveParameter] ?string $code, #[\SensitiveParameter] ?string $recoveryCode): IssuedSession
    {
        if (!$principal->isSession() || $principal->mfaSatisfied) {
            throw new IdentityException(IdentityErrorCode::MfaNotPending, 'The session does not wait for a second factor.');
        }
        $pending = Uuid::parse($principal->credentialId);

        return $this->withFactor($principal, $code, $recoveryCode, false, null, fn(): IssuedSession => $this->sessions->start($principal->userId, SessionState::Active, $pending));
    }

    /**
     * Operator recovery (`user:mfa:reset`): deletes the TOTP secret and the recovery codes of a user and ends the sessions of the user.
     *
     * @return bool true when the user had multi-factor authentication data
     *
     * @throws IdentityException `identity.user.not_found`
     */
    public function reset(string $username): bool
    {
        $name = Username::of($username);

        return $this->transactions->run(function (Connection $connection) use ($name): bool {
            $repositories = $this->repositories->create($connection);
            $user = $repositories->users->findByUsername($name) ?? throw new IdentityException(IdentityErrorCode::UserNotFound, 'The user does not exist.');
            $had = $repositories->totp->delete($user->id);
            $repositories->recoveryCodes->deleteByUser($user->id);
            $this->revoker->revokeSessions($connection, $user->id);
            $this->audit->record($connection, AuditActor::cli(), 'identity.mfa.reset', 'user', $user->id->toString(), details: ['hadMfa' => $had]);

            return $had;
        });
    }

    /**
     * Checks a second factor and, when it is valid, runs `$onSuccess` in the same transaction.
     *
     * @template T
     *
     * @param \Closure(IdentityRepositories): T $onSuccess
     * @param bool $requireEnabled true for the management calls: no confirmed enrolment gives `identity.mfa.not_enrolled`
     * @param string|null $auditAction audit action written in the same transaction after a valid factor; null writes nothing (the login step)
     *
     * @return T
     */
    private function withFactor(Principal $principal, #[\SensitiveParameter] ?string $code, #[\SensitiveParameter] ?string $recoveryCode, bool $requireEnabled, ?string $auditAction, \Closure $onSuccess): mixed
    {
        $key = $this->throttleKey($principal);
        $this->assertNotThrottled($key);
        $now = $this->clock->now();

        $result = null;
        $valid = $this->transactions->run(function (Connection $connection) use ($principal, $code, $recoveryCode, $requireEnabled, $auditAction, $onSuccess, $now, &$result): bool {
            $repositories = $this->repositories->create($connection);
            if ($requireEnabled && $repositories->totp->find($principal->userId)?->isConfirmed() !== true) {
                throw new IdentityException(IdentityErrorCode::MfaNotEnrolled, 'Multi-factor authentication is not enabled.');
            }
            if (!$this->consumeFactor($repositories, $principal->userId, $code, $recoveryCode, $now)) {
                return false;
            }
            $result = $onSuccess($repositories);
            if ($auditAction !== null) {
                $this->audit->record($connection, AuditActor::fromPrincipal($principal), $auditAction, 'user', $principal->userId->toString());
            }

            return true;
        });

        return $this->finish($principal, $key, $code !== null ? 'code' : 'recoveryCode', $valid ? $result : null);
    }

    /**
     * Counts a failure and throws, or clears the counter and returns the result.
     *
     * @template T
     *
     * @param Principal $principal the actor of the audit row written for a failure
     * @param string $field name of the request member that held the factor (context for the field error)
     * @param T|null $result null stands for "the factor was not valid" (a valid outcome is never null)
     *
     * @return T
     */
    private function finish(Principal $principal, string $key, string $field, mixed $result): mixed
    {
        if ($result === null) {
            $this->throttle->recordFailure(ThrottleScope::Mfa, $key);
            // Own transaction: the work rolled back, the failed attempt stays visible. The factor kind is stored, never the code.
            $this->audit->failed(AuditActor::fromPrincipal($principal), 'identity.mfa.verify', 'user', $principal->userId->toString(), ['factor' => $field === 'code' ? 'totp' : 'recovery']);

            throw new IdentityException(IdentityErrorCode::MfaInvalidCode, 'The code is not valid.', ['field' => $field]);
        }
        $this->throttle->reset(ThrottleScope::Mfa, $key);

        return $result;
    }

    /**
     * Checks a TOTP code or a recovery code and consumes it. Must run inside the transaction of the work it allows.
     */
    private function consumeFactor(IdentityRepositories $repositories, UserId $userId, #[\SensitiveParameter] ?string $code, #[\SensitiveParameter] ?string $recoveryCode, \DateTimeImmutable $now): bool
    {
        if ($code !== null) {
            $enrolment = $repositories->totp->find($userId);
            if ($enrolment === null || !$enrolment->isConfirmed()) {
                return false;
            }
            $step = $this->checker->matchStep($this->cipher->decrypt($enrolment->keyId, $enrolment->ciphertext), $code, $now);

            // The conditional UPDATE is the replay barrier: it fails when the step is not greater than the last used one.
            return $step !== null && $repositories->totp->advanceStep($userId, $step);
        }
        $normalized = $recoveryCode === null ? null : RecoveryCodes::normalize($recoveryCode);
        if ($normalized === null) {
            return false;
        }
        foreach ($repositories->recoveryCodes->listUnused($userId) as $stored) {
            if ($this->hasher->verify($normalized, $stored->hash)) {
                return $repositories->recoveryCodes->markUsed($stored->id, $now);
            }
        }

        return false;
    }

    /**
     * Replaces every recovery code of the user.
     *
     * @return list<string> the new codes as shown to the user
     */
    private function storeNewRecoveryCodes(IdentityRepositories $repositories, UserId $userId, \DateTimeImmutable $now): array
    {
        $repositories->recoveryCodes->deleteByUser($userId);
        $shown = [];
        foreach (RecoveryCodes::generate() as $code) {
            $repositories->recoveryCodes->insert(Uuid::generate(), $userId, $this->hasher->hash($code), $now);
            $shown[] = RecoveryCodes::format($code);
        }

        return $shown;
    }

    private function throttleKey(Principal $principal): string
    {
        return ThrottleService::accountKey($principal->username);
    }

    /**
     * @throws ThrottledException
     */
    private function assertNotThrottled(string $key): void
    {
        $wait = $this->throttle->retryAfter(ThrottleScope::Mfa, $key);
        if ($wait > 0) {
            throw new ThrottledException($wait);
        }
    }
}
