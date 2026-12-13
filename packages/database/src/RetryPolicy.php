<?php

declare(strict_types=1);

namespace ChartaVacua\Database;

/**
 * Retry rules of {@see TransactionManager::runWithRetry()} (ADR-023 section 4).
 *
 * Defaults: 3 attempts in total, exponential backoff from 20 ms with full
 * jitter, at most 200 ms between attempts.
 */
final readonly class RetryPolicy
{
    /**
     * @throws \InvalidArgumentException when a value is out of range
     */
    public function __construct(
        public int $maxAttempts = 3,
        public int $baseDelayMs = 20,
        public int $maxDelayMs = 200,
    ) {
        if ($maxAttempts < 1 || $baseDelayMs < 0 || $maxDelayMs < $baseDelayMs) {
            throw new \InvalidArgumentException('Invalid retry policy.');
        }
    }

    /**
     * Upper bound of the delay before the next attempt, in milliseconds.
     * The real delay is a random value between 0 and this bound (full jitter).
     *
     * @param int $failedAttempt number of the attempt that just failed, starting at 1
     */
    public function delayCeilingMs(int $failedAttempt): int
    {
        $shift = min(max($failedAttempt - 1, 0), 20);

        return min($this->maxDelayMs, $this->baseDelayMs << $shift);
    }
}
