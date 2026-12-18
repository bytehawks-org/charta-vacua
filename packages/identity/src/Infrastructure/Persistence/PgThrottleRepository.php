<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Infrastructure\Persistence;

use ChartaVacua\Database\Connection;
use ChartaVacua\Identity\Domain\Throttle\ThrottleRepository;
use ChartaVacua\Identity\Domain\Throttle\ThrottleScope;

/**
 * PostgreSQL implementation of {@see ThrottleRepository} for `cv_identity_throttle`.
 */
final class PgThrottleRepository implements ThrottleRepository
{
    public function __construct(private readonly Connection $connection) {}

    public function find(ThrottleScope $scope, string $keyHash): ?array
    {
        $row = $this->connection->fetchOne(
            "SELECT window_start, failures FROM cv_identity_throttle WHERE scope = :scope AND key_hash = decode(:hash, 'hex')",
            ['scope' => $scope->value, 'hash' => bin2hex($keyHash)],
        );

        return $row === null ? null : ['windowStart' => Timestamp::fromSql((string) $row['window_start']), 'failures' => (int) $row['failures']];
    }

    public function recordFailure(ThrottleScope $scope, string $keyHash, \DateTimeImmutable $now, \DateTimeImmutable $cutoff): void
    {
        $this->connection->execute(
            "INSERT INTO cv_identity_throttle (scope, key_hash, window_start, failures)
             VALUES (:scope, decode(:hash, 'hex'), CAST(:now AS timestamptz), 1)
             ON CONFLICT (scope, key_hash) DO UPDATE SET
                 failures = CASE WHEN cv_identity_throttle.window_start <= CAST(:cutoff AS timestamptz) THEN 1 ELSE cv_identity_throttle.failures + 1 END,
                 window_start = CASE WHEN cv_identity_throttle.window_start <= CAST(:cutoff AS timestamptz) THEN CAST(:now AS timestamptz) ELSE cv_identity_throttle.window_start END",
            ['scope' => $scope->value, 'hash' => bin2hex($keyHash), 'now' => Timestamp::toSql($now), 'cutoff' => Timestamp::toSql($cutoff)],
        );
    }

    public function delete(ThrottleScope $scope, string $keyHash): void
    {
        $this->connection->execute(
            "DELETE FROM cv_identity_throttle WHERE scope = :scope AND key_hash = decode(:hash, 'hex')",
            ['scope' => $scope->value, 'hash' => bin2hex($keyHash)],
        );
    }

    public function deleteExpiredOfScope(ThrottleScope $scope, \DateTimeImmutable $cutoff, int $limit): int
    {
        return $this->connection->execute(
            'DELETE FROM cv_identity_throttle
              WHERE ctid IN (SELECT ctid FROM cv_identity_throttle WHERE scope = :scope AND window_start <= CAST(:cutoff AS timestamptz) LIMIT :limit)',
            ['scope' => $scope->value, 'cutoff' => Timestamp::toSql($cutoff), 'limit' => $limit],
        );
    }

    public function deleteExpired(\DateTimeImmutable $cutoff): int
    {
        return $this->connection->execute(
            'DELETE FROM cv_identity_throttle WHERE window_start <= CAST(:cutoff AS timestamptz)',
            ['cutoff' => Timestamp::toSql($cutoff)],
        );
    }
}
