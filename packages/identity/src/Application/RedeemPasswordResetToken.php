<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Identity\Audit\AuditActor;
use ChartaVacua\Identity\Audit\AuditRecorder;
use ChartaVacua\Identity\Domain\Password\PasswordHasher;
use ChartaVacua\Identity\Domain\Password\PasswordPolicy;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Identity\PasswordPolicyException;
use ChartaVacua\Kernel\Clock\Clock;

/**
 * Redeems a reset token and sets the new password (ADR-025 section 2).
 *
 * One transaction: lock the token row by hash, check it is unused and
 * unexpired, lock the user and check the user is active, check the policy,
 * store the hash, mark the token used, revoke the credentials. A policy
 * failure rolls back, so the token stays usable. An unknown, expired or used
 * token, and a disabled or missing user, all give the same
 * `identity.reset.invalid_token`: the caller learns nothing else.
 */
final readonly class RedeemPasswordResetToken
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepositoryFactory $repositories,
        private PasswordPolicy $policy,
        private PasswordHasher $hasher,
        private CredentialRevoker $revoker,
        private Clock $clock,
        private AuditRecorder $audit,
    ) {}

    /**
     * @throws IdentityException `identity.reset.invalid_token`
     * @throws PasswordPolicyException when the new password breaks the policy
     */
    public function execute(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $newPassword): void
    {
        if (!ResetTokens::hasValidFormat($token)) {
            throw self::invalid();
        }
        $hash = ResetTokens::hash($token);
        $now = $this->clock->now();

        $this->transactions->run(function (Connection $connection) use ($hash, $newPassword, $now): void {
            $repositories = $this->repositories->create($connection);
            $reset = $repositories->resets->findByTokenHashForUpdate($hash);
            if ($reset === null || $reset->usedAt !== null || $reset->expiresAt <= $now) {
                throw self::invalid();
            }
            $user = $repositories->users->findForUpdate($reset->userId);
            if ($user === null || !$user->isActive()) {
                throw self::invalid();
            }
            $violations = $this->policy->violations($newPassword, $user->username->value);
            if ($violations !== []) {
                throw new PasswordPolicyException($violations);
            }
            $repositories->users->setPasswordHash($user->id, $this->hasher->hash($newPassword), $now);
            if (!$repositories->resets->markUsed($reset->id, $now)) {
                throw self::invalid();
            }
            $this->revoker->revokeSessions($connection, $user->id);
            // The holder of the reset token acts as the user whose password changes.
            $this->audit->record($connection, AuditActor::user($user->id), 'identity.password.reset', 'user', $user->id->toString());
        });
    }

    private static function invalid(): IdentityException
    {
        return new IdentityException(IdentityErrorCode::ResetInvalidToken, 'The reset token is not valid.');
    }
}
