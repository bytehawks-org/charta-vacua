<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\User;

/**
 * A user account (ADR-025 section 2).
 *
 * Personal data: username, email, display name and last login time (declared
 * for the data policy of ADR-018). The password hash is never printed: the
 * debug output hides it.
 */
final readonly class User
{
    public function __construct(
        public UserId $id,
        public Username $username,
        public ?Email $email,
        public string $displayName,
        public UserStatus $status,
        private ?string $passwordHash,
        public ?\DateTimeImmutable $passwordChangedAt,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $updatedAt,
        public ?\DateTimeImmutable $lastLoginAt,
    ) {}

    /** The Argon2id hash, or null when the user has no usable password yet. */
    public function passwordHash(): ?string
    {
        return $this->passwordHash;
    }

    public function hasPassword(): bool
    {
        return $this->passwordHash !== null;
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['id' => $this->id->toString(), 'status' => $this->status->value, 'passwordHash' => $this->passwordHash === null ? null : '***'];
    }
}
