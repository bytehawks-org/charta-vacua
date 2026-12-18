<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Infrastructure\Persistence;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Domain\Reset\PasswordReset;
use ChartaVacua\Identity\Domain\Reset\PasswordResetRepository;
use ChartaVacua\Identity\Domain\User\UserId;

/**
 * PostgreSQL implementation of {@see PasswordResetRepository} for `cv_identity_password_reset`.
 *
 * The token hash is a `bytea` column. It crosses the driver as lowercase hex
 * text (`decode(:hash, 'hex')` and `encode(token_hash, 'hex')`), so no binary
 * parameter type is needed. The lookup is by the hash value, never by the raw token.
 */
final class PgPasswordResetRepository implements PasswordResetRepository
{
    public function __construct(private readonly Connection $connection) {}

    public function insert(PasswordReset $reset): void
    {
        $this->connection->execute(
            "INSERT INTO cv_identity_password_reset (id, user_id, token_hash, created_at, expires_at, used_at, issued_by_kind, issued_by)
             VALUES (:id, :user, decode(:hash, 'hex'), CAST(:created AS timestamptz), CAST(:expires AS timestamptz), CAST(:used AS timestamptz), :kind, :issuer)",
            [
                'id' => $reset->id,
                'user' => $reset->userId,
                'hash' => bin2hex($reset->tokenHash),
                'created' => Timestamp::toSql($reset->createdAt),
                'expires' => Timestamp::toSql($reset->expiresAt),
                'used' => $reset->usedAt === null ? null : Timestamp::toSql($reset->usedAt),
                'kind' => $reset->issuedByKind,
                'issuer' => $reset->issuedBy,
            ],
        );
    }

    public function findByTokenHashForUpdate(string $tokenHash): ?PasswordReset
    {
        $row = $this->connection->fetchOne(
            "SELECT id, user_id, encode(token_hash, 'hex') AS token_hash, created_at, expires_at, used_at, issued_by_kind, issued_by
               FROM cv_identity_password_reset
              WHERE token_hash = decode(:hash, 'hex')
                FOR UPDATE",
            ['hash' => bin2hex($tokenHash)],
        );
        if ($row === null) {
            return null;
        }
        $issuer = $row['issued_by'] === null ? null : UserId::tryFromString((string) $row['issued_by']);
        $userId = UserId::tryFromString((string) $row['user_id']) ?? throw new \UnexpectedValueException('Invalid user ID in the database.');

        return new PasswordReset(
            Uuid::parse((string) $row['id']),
            $userId,
            (string) hex2bin((string) $row['token_hash']),
            Timestamp::fromSql((string) $row['created_at']),
            Timestamp::fromSql((string) $row['expires_at']),
            Timestamp::fromNullableSql($row['used_at']),
            (string) $row['issued_by_kind'],
            $issuer,
        );
    }

    public function markUsed(Uuid $id, \DateTimeImmutable $now): bool
    {
        return $this->connection->execute(
            'UPDATE cv_identity_password_reset SET used_at = CAST(:now AS timestamptz) WHERE id = :id AND used_at IS NULL',
            ['id' => $id, 'now' => Timestamp::toSql($now)],
        ) === 1;
    }

    public function deleteSpent(\DateTimeImmutable $now): int
    {
        return $this->connection->execute(
            'DELETE FROM cv_identity_password_reset WHERE used_at IS NOT NULL OR expires_at <= CAST(:now AS timestamptz)',
            ['now' => Timestamp::toSql($now)],
        );
    }
}
