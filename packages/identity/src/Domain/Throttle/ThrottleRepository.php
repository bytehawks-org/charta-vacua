<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Throttle;

/**
 * Persistence of failure counters, on the connection of the calling transaction.
 * A key is the 32-byte HMAC of the real key (see the throttle service).
 */
interface ThrottleRepository
{
    /**
     * @return array{windowStart: \DateTimeImmutable, failures: int}|null
     */
    public function find(ThrottleScope $scope, string $keyHash): ?array;

    /**
     * Counts one failure in one statement (`ON CONFLICT`): a counter whose window
     * started at or before `$cutoff` starts a new window with one failure.
     */
    public function recordFailure(ThrottleScope $scope, string $keyHash, \DateTimeImmutable $now, \DateTimeImmutable $cutoff): void;

    public function delete(ThrottleScope $scope, string $keyHash): void;

    /**
     * Deletes at most `$limit` expired counters of one scope (opportunistic cleanup on write).
     *
     * @return int number of deleted rows
     */
    public function deleteExpiredOfScope(ThrottleScope $scope, \DateTimeImmutable $cutoff, int $limit): int;

    /** @return int number of deleted rows whose window started at or before `$cutoff` */
    public function deleteExpired(\DateTimeImmutable $cutoff): int;
}
