<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Audit\AuditActor;
use ChartaVacua\Identity\Audit\AuditRecorder;
use ChartaVacua\Identity\Domain\Reset\PasswordReset;
use ChartaVacua\Identity\Domain\User\User;
use ChartaVacua\Identity\Domain\User\UserId;
use ChartaVacua\Identity\Domain\User\Username;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Kernel\Clock\Clock;

/**
 * Issues a one-time password reset token for an active user (ADR-025 section 2).
 * The raw token is returned once; only its SHA-256 hash is stored. Earlier
 * tokens of the user stay valid until they expire or are used. The issue is audited
 * (`identity.password.reset_issue`) in the same transaction; the token never appears in the audit row.
 */
final readonly class IssuePasswordResetToken
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepositoryFactory $repositories,
        private Clock $clock,
        private AuditRecorder $audit,
    ) {}

    /**
     * @param UserId|null $issuedBy the administrator, when issued through the API; null for the CLI
     * @param AuditActor|null $actor who issues the token; null is the operator
     *
     * @throws IdentityException `identity.user.not_found`, `identity.user.disabled`
     */
    public function execute(string $username, ?UserId $issuedBy = null, ?AuditActor $actor = null): IssuedResetToken
    {
        $name = Username::of($username);

        return $this->transactions->run(function (Connection $connection) use ($name, $issuedBy, $actor): IssuedResetToken {
            $user = $this->repositories->create($connection)->users->findByUsername($name) ?? throw new IdentityException(IdentityErrorCode::UserNotFound, 'The user does not exist.');

            return $this->issueFor($connection, $user, $issuedBy, $actor ?? AuditActor::cli());
        });
    }

    /**
     * Issues the token inside the transaction of the caller, so the token and its audit row commit with the caller's change.
     *
     * @throws IdentityException `identity.user.disabled`
     */
    public function issueFor(Connection $connection, User $user, ?UserId $issuedBy, AuditActor $actor): IssuedResetToken
    {
        if (!$user->isActive()) {
            throw new IdentityException(IdentityErrorCode::UserDisabled, 'The user is disabled.');
        }
        $raw = ResetTokens::generate();
        $now = $this->clock->now();
        $expires = $now->modify('+' . ResetTokens::LIFETIME_SECONDS . ' seconds');
        $this->repositories->create($connection)->resets->insert(new PasswordReset(
            Uuid::generate(),
            $user->id,
            ResetTokens::hash($raw),
            $now,
            $expires,
            null,
            $issuedBy === null ? PasswordReset::ISSUED_BY_CLI : PasswordReset::ISSUED_BY_USER,
            $issuedBy,
        ));
        $this->audit->record($connection, $actor, 'identity.password.reset_issue', 'user', $user->id->toString());

        return new IssuedResetToken($raw, $expires);
    }
}
