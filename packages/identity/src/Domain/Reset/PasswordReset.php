<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Reset;

use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Domain\User\UserId;

/**
 * One password reset token record. Only the SHA-256 hash of the raw token is stored.
 */
final readonly class PasswordReset
{
    public const string ISSUED_BY_CLI = 'cli';
    public const string ISSUED_BY_USER = 'user';

    /**
     * @param string $tokenHash 32 raw bytes: SHA-256 of the raw token
     * @param string $issuedByKind `cli` or `user`
     * @param UserId|null $issuedBy the administrator who issued it through the API; null for the CLI
     */
    public function __construct(
        public Uuid $id,
        public UserId $userId,
        public string $tokenHash,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $expiresAt,
        public ?\DateTimeImmutable $usedAt,
        public string $issuedByKind,
        public ?UserId $issuedBy,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['id' => $this->id->toString(), 'userId' => $this->userId->toString(), 'tokenHash' => '***'];
    }
}
