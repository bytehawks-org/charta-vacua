<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Mfa;

use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Domain\User\UserId;

/**
 * Persistence of recovery codes, on the connection of the calling transaction.
 */
interface RecoveryCodeRepository
{
    public function insert(Uuid $id, UserId $userId, string $hash, \DateTimeImmutable $now): void;

    /** @return list<StoredRecoveryCode> the codes of the user that are not used yet */
    public function listUnused(UserId $userId): array;

    /**
     * Marks a code as used, once (one atomic conditional UPDATE).
     *
     * @return bool false when the code was already used or does not exist
     */
    public function markUsed(Uuid $id, \DateTimeImmutable $now): bool;

    /** @return int number of deleted codes (used ones included) */
    public function deleteByUser(UserId $userId): int;

    public function countUnused(UserId $userId): int;
}
