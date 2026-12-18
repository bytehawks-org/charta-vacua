<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Domain\Reset\PasswordReset;
use ChartaVacua\Identity\Domain\User\UserId;
use ChartaVacua\Identity\Domain\User\Username;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Kernel\Clock\Clock;

/**
 * Issues a one-time password reset token for an active user (ADR-025 section 2).
 * The raw token is returned once; only its SHA-256 hash is stored. Earlier
 * tokens of the user stay valid until they expire or are used.
 */
final readonly class IssuePasswordResetToken
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepositoryFactory $repositories,
        private Clock $clock,
    ) {}

    /**
     * @param UserId|null $issuedBy the administrator, when issued through the API; null for the CLI
     *
     * @throws IdentityException `identity.user.not_found`, `identity.user.disabled`
     */
    public function execute(string $username, ?UserId $issuedBy = null): IssuedResetToken
    {
        $name = Username::of($username);
        $raw = ResetTokens::generate();
        $now = $this->clock->now();
        $expires = $now->modify('+' . ResetTokens::LIFETIME_SECONDS . ' seconds');

        $this->transactions->run(function (Connection $connection) use ($name, $raw, $now, $expires, $issuedBy): void {
            $repositories = $this->repositories->create($connection);
            $user = $repositories->users->findByUsername($name) ?? throw new IdentityException(IdentityErrorCode::UserNotFound, 'The user does not exist.');
            if (!$user->isActive()) {
                throw new IdentityException(IdentityErrorCode::UserDisabled, 'The user is disabled.');
            }
            $repositories->resets->insert(new PasswordReset(
                Uuid::generate(),
                $user->id,
                ResetTokens::hash($raw),
                $now,
                $expires,
                null,
                $issuedBy === null ? PasswordReset::ISSUED_BY_CLI : PasswordReset::ISSUED_BY_USER,
                $issuedBy,
            ));
        });

        return new IssuedResetToken($raw, $expires);
    }
}
