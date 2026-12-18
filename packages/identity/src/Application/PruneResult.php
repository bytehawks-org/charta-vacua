<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

/**
 * Counts of the rows that {@see PruneExpired} deleted.
 */
final readonly class PruneResult
{
    public function __construct(
        public int $sessions,
        public int $throttles,
        public int $resetTokens,
    ) {}
}
