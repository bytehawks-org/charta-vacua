<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Identity\Domain\Secret\SecretKey;
use ChartaVacua\Identity\Domain\Throttle\ThrottleScope;
use ChartaVacua\Kernel\Clock\Clock;

/**
 * Failure counters per account, address and reset (ADR-025 section 4).
 *
 * Counters use a fixed window of {@see ThrottleScope::WINDOW_SECONDS}, started by the first failure.
 * When the failures of a window reach the limit of the scope, {@see self::retryAfter()} returns the
 * seconds until the window ends. The caller checks BEFORE it verifies a password, so a throttled client
 * costs no hashing. While throttled, no further failure is counted: the window does not extend.
 *
 * Keys are never stored in clear: the key is the HMAC-SHA-256 of `<scope> NUL <key>` under a subkey of
 * `app.secret_key`. An unknown username is therefore as invisible as a known one.
 *
 * Counters are written in their own short transaction with a retry (deadlock, serialization failure),
 * and separate from the use case that failed, so a failure is counted even when that use case rolls back.
 * Each write also deletes a bounded number of expired counters of the same scope.
 */
final readonly class ThrottleService
{
    /** Most expired counters removed by one write. */
    private const int CLEANUP_BATCH = 20;

    /** Longest account key that is hashed; a longer input cannot be a valid username. */
    private const int MAX_KEY_BYTES = 256;

    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepositoryFactory $repositories,
        private Clock $clock,
        private SecretKey $secretKey,
    ) {}

    /**
     * Normalizes a username for the account key: ASCII lowercase, trimmed, bounded.
     */
    public static function accountKey(string $username): string
    {
        return substr(strtr(trim($username), 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz'), 0, self::MAX_KEY_BYTES);
    }

    /**
     * @return int seconds to wait (at least 1), or 0 when the attempt is allowed
     */
    public function retryAfter(ThrottleScope $scope, string $key): int
    {
        $hash = $this->keyHash($scope, $key);
        $now = $this->clock->now();
        $row = $this->transactions->run(fn(Connection $connection): ?array => $this->repositories->create($connection)->throttles->find($scope, $hash));
        if ($row === null || $row['failures'] < $scope->limit()) {
            return 0;
        }
        $end = $row['windowStart']->getTimestamp() + ThrottleScope::WINDOW_SECONDS;

        return max(0, $end - $now->getTimestamp());
    }

    /**
     * Counts one failure, unless the scope is already at its limit.
     */
    public function recordFailure(ThrottleScope $scope, string $key): void
    {
        if ($this->retryAfter($scope, $key) > 0) {
            return;
        }
        $hash = $this->keyHash($scope, $key);
        $now = $this->clock->now();
        $cutoff = $now->modify(sprintf('-%d seconds', ThrottleScope::WINDOW_SECONDS));

        $this->transactions->runWithRetry(function (Connection $connection) use ($scope, $hash, $now, $cutoff): void {
            $throttles = $this->repositories->create($connection)->throttles;
            $throttles->recordFailure($scope, $hash, $now, $cutoff);
            $throttles->deleteExpiredOfScope($scope, $cutoff, self::CLEANUP_BATCH);
        });
    }

    /** Clears one counter (after a successful login). */
    public function reset(ThrottleScope $scope, string $key): void
    {
        $hash = $this->keyHash($scope, $key);
        $this->transactions->runWithRetry(function (Connection $connection) use ($scope, $hash): void {
            $this->repositories->create($connection)->throttles->delete($scope, $hash);
        });
    }

    private function keyHash(ThrottleScope $scope, string $key): string
    {
        return hash_hmac('sha256', $scope->value . "\0" . $key, $this->secretKey->derive('throttle'), true);
    }
}
