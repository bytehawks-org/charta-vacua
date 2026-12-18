<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Session;

use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Domain\User\UserId;

/**
 * A server-side session row (ADR-025 section 3). The raw session token is not
 * part of it: only its hash is stored. The CSRF token is a secret bound to the
 * session; the debug output hides it.
 */
final readonly class Session
{
    /**
     * @param string $csrfToken 32 raw bytes
     */
    public function __construct(
        public Uuid $id,
        public UserId $userId,
        #[\SensitiveParameter]
        private string $csrfToken,
        public SessionState $state,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $lastSeenAt,
        public \DateTimeImmutable $authenticatedAt,
        public \DateTimeImmutable $idleExpiresAt,
        public \DateTimeImmutable $absoluteExpiresAt,
    ) {}

    /** The CSRF token as it travels in the `X-CSRF-Token` header: base64url without padding. */
    public function csrfText(): string
    {
        return rtrim(strtr(base64_encode($this->csrfToken), '+/', '-_'), '=');
    }

    /** The CSRF token as 32 raw bytes, for the repository. */
    public function csrfBytes(): string
    {
        return $this->csrfToken;
    }

    public function isExpiredAt(\DateTimeImmutable $now): bool
    {
        return $now >= $this->idleExpiresAt || $now >= $this->absoluteExpiresAt;
    }

    public function withActivity(\DateTimeImmutable $lastSeen, \DateTimeImmutable $idleExpires): self
    {
        return new self($this->id, $this->userId, $this->csrfToken, $this->state, $this->createdAt, $lastSeen, $this->authenticatedAt, $idleExpires, $this->absoluteExpiresAt);
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['id' => $this->id->toString(), 'state' => $this->state->value, 'csrfToken' => '***'];
    }
}
