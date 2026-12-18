<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Infrastructure\Persistence;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Domain\Mfa\RecoveryCodeRepository;
use ChartaVacua\Identity\Domain\Mfa\StoredRecoveryCode;
use ChartaVacua\Identity\Domain\User\UserId;

/**
 * PostgreSQL implementation of {@see RecoveryCodeRepository} for `cv_identity_recovery_code`.
 */
final class PgRecoveryCodeRepository implements RecoveryCodeRepository
{
    public function __construct(private readonly Connection $connection) {}

    public function insert(Uuid $id, UserId $userId, string $hash, \DateTimeImmutable $now): void
    {
        $this->connection->execute(
            'INSERT INTO cv_identity_recovery_code (id, user_id, code_hash, created_at) VALUES (:id, :user, :hash, CAST(:now AS timestamptz))',
            ['id' => $id, 'user' => $userId, 'hash' => $hash, 'now' => Timestamp::toSql($now)],
        );
    }

    public function listUnused(UserId $userId): array
    {
        return array_map(
            static fn(array $row): StoredRecoveryCode => new StoredRecoveryCode(Uuid::parse((string) $row['id']), (string) $row['code_hash']),
            $this->connection->fetchAll('SELECT id, code_hash FROM cv_identity_recovery_code WHERE user_id = :user AND used_at IS NULL ORDER BY created_at, id', ['user' => $userId]),
        );
    }

    public function markUsed(Uuid $id, \DateTimeImmutable $now): bool
    {
        return $this->connection->execute(
            'UPDATE cv_identity_recovery_code SET used_at = CAST(:now AS timestamptz) WHERE id = :id AND used_at IS NULL',
            ['id' => $id, 'now' => Timestamp::toSql($now)],
        ) === 1;
    }

    public function deleteByUser(UserId $userId): int
    {
        return $this->connection->execute('DELETE FROM cv_identity_recovery_code WHERE user_id = :user', ['user' => $userId]);
    }

    public function countUnused(UserId $userId): int
    {
        return (int) ($this->connection->fetchOne('SELECT count(*) AS n FROM cv_identity_recovery_code WHERE user_id = :user AND used_at IS NULL', ['user' => $userId])['n'] ?? 0);
    }
}
