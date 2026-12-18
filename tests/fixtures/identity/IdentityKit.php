<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Identity;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\PdoConnection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Identity\Application\CreateUser;
use ChartaVacua\Identity\Audit\AuditRecorder;
use ChartaVacua\Identity\Application\CredentialRevoker;
use ChartaVacua\Identity\Application\DisableUser;
use ChartaVacua\Identity\Application\GetUser;
use ChartaVacua\Identity\Application\IdentityUseCases;
use ChartaVacua\Identity\Application\IssuePasswordResetToken;
use ChartaVacua\Identity\Application\ListUsers;
use ChartaVacua\Identity\Application\NoopCredentialRevoker;
use ChartaVacua\Identity\Application\RedeemPasswordResetToken;
use ChartaVacua\Identity\Application\SetPassword;
use ChartaVacua\Identity\Domain\Password\PasswordHasher;
use ChartaVacua\Identity\Domain\Password\PasswordPolicy;
use ChartaVacua\Identity\Domain\User\UserId;
use ChartaVacua\Identity\Infrastructure\Persistence\PgRepositoryFactory;
use ChartaVacua\Kernel\Clock\Clock;

/**
 * Builds the identity use cases with a cheap Argon2id configuration (64 KiB, 1 pass) so that tests stay fast.
 */
final class IdentityKit
{
    private function __construct() {}

    public static function hasher(): PasswordHasher
    {
        return new PasswordHasher(64, 1, 1);
    }

    /** The audit recorder of the identity tests: no request, so no correlation ID. */
    public static function audit(TransactionManager $transactions, Clock $clock): AuditRecorder
    {
        return new AuditRecorder($transactions, $clock, static fn(): ?string => null);
    }

    public static function useCases(PdoConnection $connection, Clock $clock, ?CredentialRevoker $revoker = null): IdentityUseCases
    {
        $revoker ??= new NoopCredentialRevoker();
        $transactions = new TransactionManager($connection);
        $repositories = new PgRepositoryFactory();
        $policy = new PasswordPolicy();
        $hasher = self::hasher();
        $audit = self::audit($transactions, $clock);

        return new IdentityUseCases(
            new CreateUser($transactions, $repositories, $policy, $hasher, $clock, $audit),
            new SetPassword($transactions, $repositories, $policy, $hasher, $revoker, $clock, $audit),
            new DisableUser($transactions, $repositories, $revoker, $clock, $audit),
            new IssuePasswordResetToken($transactions, $repositories, $clock, $audit),
            new RedeemPasswordResetToken($transactions, $repositories, $policy, $hasher, $revoker, $clock, $audit),
            new GetUser($transactions, $repositories),
            new ListUsers($transactions, $repositories),
        );
    }
}

/**
 * Records revocations; can be told to fail, to test the rollback.
 */
final class RecordingRevoker implements CredentialRevoker
{
    /** @var list<string> */
    public array $revoked = [];

    public function __construct(private readonly bool $fail = false) {}

    /** @var list<string> users whose sessions-only revocation was asked (password flows) */
    public array $sessionsOnly = [];

    /** @var list<string> users whose full revocation (sessions and tokens) was asked (disable) */
    public array $full = [];

    public function revokeAll(Connection $connection, UserId $userId): void
    {
        $this->record($userId);
        $this->full[] = $userId->toString();
    }

    public function revokeSessions(Connection $connection, UserId $userId): void
    {
        $this->record($userId);
        $this->sessionsOnly[] = $userId->toString();
    }

    private function record(UserId $userId): void
    {
        if ($this->fail) {
            throw new \RuntimeException('revoker failed');
        }
        $this->revoked[] = $userId->toString();
    }
}
