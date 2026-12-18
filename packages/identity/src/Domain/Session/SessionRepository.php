<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Session;

use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Domain\User\UserId;

/**
 * Persistence of sessions, on the connection of the calling transaction.
 * Tokens are identified by the SHA-256 hash (32 raw bytes) of the raw token.
 */
interface SessionRepository
{
    public function insert(Session $session, string $tokenHash): void;

    public function findByTokenHash(string $tokenHash): ?Session;

    /** Stores a new last-seen time and idle expiry. */
    public function touch(Uuid $id, \DateTimeImmutable $lastSeen, \DateTimeImmutable $idleExpires): void;

    public function delete(Uuid $id): bool;

    /** @return int number of deleted sessions */
    public function deleteByUser(UserId $userId): int;

    /** @return int number of deleted sessions; the session `$keep` stays */
    public function deleteByUserExcept(UserId $userId, Uuid $keep): int;

    /** @return int number of deleted sessions whose idle or absolute expiry has passed */
    public function deleteExpired(\DateTimeImmutable $now): int;
}
