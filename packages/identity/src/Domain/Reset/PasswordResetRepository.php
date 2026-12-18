<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Reset;

use ChartaVacua\Database\Uuid;

/**
 * Persistence of reset tokens, on the connection of the calling transaction.
 */
interface PasswordResetRepository
{
    public function insert(PasswordReset $reset): void;

    /**
     * Finds a record by the SHA-256 hash of the raw token and locks its row, so
     * two concurrent redemptions of one token cannot both succeed.
     */
    public function findByTokenHashForUpdate(string $tokenHash): ?PasswordReset;

    /**
     * @return bool false when the token was already used
     */
    public function markUsed(Uuid $id, \DateTimeImmutable $now): bool;

    /**
     * Deletes tokens that are used or expired (cleanup by `identity:prune`).
     *
     * @return int number of deleted tokens
     */
    public function deleteSpent(\DateTimeImmutable $now): int;
}
