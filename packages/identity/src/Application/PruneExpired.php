<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Identity\Domain\Throttle\ThrottleScope;
use ChartaVacua\Kernel\Clock\Clock;

/**
 * Deletes data that has no use any more: expired sessions, throttle counters whose window ended, and
 * reset tokens that are used or expired. It never touches a live row. Run it from `identity:prune`, for example in a schedule.
 */
final readonly class PruneExpired
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepositoryFactory $repositories,
        private Clock $clock,
    ) {}

    public function execute(): PruneResult
    {
        $now = $this->clock->now();
        $cutoff = $now->modify(sprintf('-%d seconds', ThrottleScope::WINDOW_SECONDS));

        return $this->transactions->run(function (Connection $connection) use ($now, $cutoff): PruneResult {
            $repositories = $this->repositories->create($connection);

            return new PruneResult(
                $repositories->sessions->deleteExpired($now),
                $repositories->throttles->deleteExpired($cutoff),
                $repositories->resets->deleteSpent($now),
            );
        });
    }
}
