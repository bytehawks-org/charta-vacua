<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Token;

use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Domain\User\UserId;

/**
 * A personal access token row (ADR-025 section 5). Neither the token string nor its hash is part of it.
 */
final readonly class AccessToken
{
    /**
     * @param list<string>|null $permissions the permission list of the token; null means every permission of the user
     */
    public function __construct(
        public Uuid $id,
        public UserId $userId,
        public string $name,
        public string $prefix,
        public ?array $permissions,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $expiresAt,
        public ?\DateTimeImmutable $lastUsedAt,
        public ?\DateTimeImmutable $revokedAt,
    ) {}

    /** A token is usable while it is not revoked and its expiry has not passed. */
    public function isUsableAt(\DateTimeImmutable $now): bool
    {
        return $this->revokedAt === null && $this->expiresAt > $now;
    }
}
