<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Token;

use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Domain\User\UserId;

/**
 * Persistence of personal access tokens, on the connection of the calling transaction.
 * Tokens are identified by the SHA-256 hash (32 raw bytes) of the full token string.
 */
interface AccessTokenRepository
{
    public function insert(AccessToken $token, string $tokenHash): void;

    public function findByTokenHash(string $tokenHash): ?AccessToken;

    public function find(Uuid $id): ?AccessToken;

    /**
     * Tokens of a user that are not revoked (expired ones included), newest first, at most 500.
     *
     * @return list<AccessToken>
     */
    public function listActiveByUser(UserId $userId): array;

    /**
     * Every token of a user, revoked ones included, newest first, at most 1,000 (operator view).
     *
     * @return list<AccessToken>
     */
    public function listAllByUser(UserId $userId): array;

    /** @return bool true when the token was revoked now; false when it does not exist or was revoked before */
    public function revoke(Uuid $id, \DateTimeImmutable $now): bool;

    /** @return int number of tokens revoked now */
    public function revokeAllByUser(UserId $userId, \DateTimeImmutable $now): int;

    /**
     * Stores the last use time when the stored one is missing or older than `$minInterval` seconds.
     *
     * @return bool true when a write happened
     */
    public function touchLastUsed(Uuid $id, \DateTimeImmutable $now, int $minInterval): bool;
}
