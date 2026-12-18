<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Mfa;

use ChartaVacua\Identity\Domain\User\UserId;

/**
 * The TOTP enrolment of one user (ADR-025 section 6). It is pending until `confirmedAt` is set.
 *
 * The secret exists only as ciphertext; the debug output hides it.
 */
final readonly class TotpEnrolment
{
    public function __construct(
        public UserId $userId,
        #[\SensitiveParameter]
        public string $ciphertext,
        public int $keyId,
        public ?\DateTimeImmutable $confirmedAt,
        public ?int $lastUsedStep,
        public \DateTimeImmutable $createdAt,
    ) {}

    public function isConfirmed(): bool
    {
        return $this->confirmedAt !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['userId' => $this->userId->toString(), 'confirmed' => $this->isConfirmed(), 'ciphertext' => '***'];
    }
}
