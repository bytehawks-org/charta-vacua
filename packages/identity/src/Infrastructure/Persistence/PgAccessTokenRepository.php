<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Infrastructure\Persistence;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Domain\Token\AccessToken;
use ChartaVacua\Identity\Domain\Token\AccessTokenRepository;
use ChartaVacua\Identity\Domain\User\UserId;

/**
 * PostgreSQL implementation of {@see AccessTokenRepository} for `cv_identity_token`.
 * The hash travels as hex text and `decode()`; the permission list as JSON text cast to `jsonb`.
 */
final class PgAccessTokenRepository implements AccessTokenRepository
{
    private const string COLUMNS = 'id, user_id, name, prefix, CAST(permissions AS text) AS permissions, created_at, expires_at, last_used_at, revoked_at';

    public function __construct(private readonly Connection $connection) {}

    public function insert(AccessToken $token, string $tokenHash): void
    {
        $this->connection->execute(
            "INSERT INTO cv_identity_token (id, user_id, name, prefix, token_hash, permissions, created_at, expires_at)
             VALUES (:id, :user, :name, :prefix, decode(:hash, 'hex'), CAST(:permissions AS jsonb), CAST(:created AS timestamptz), CAST(:expires AS timestamptz))",
            [
                'id' => $token->id,
                'user' => $token->userId,
                'name' => $token->name,
                'prefix' => $token->prefix,
                'hash' => bin2hex($tokenHash),
                'permissions' => $token->permissions === null ? null : json_encode($token->permissions, JSON_THROW_ON_ERROR),
                'created' => Timestamp::toSql($token->createdAt),
                'expires' => Timestamp::toSql($token->expiresAt),
            ],
        );
    }

    public function findByTokenHash(string $tokenHash): ?AccessToken
    {
        $row = $this->connection->fetchOne(
            "SELECT " . self::COLUMNS . " FROM cv_identity_token WHERE token_hash = decode(:hash, 'hex')",
            ['hash' => bin2hex($tokenHash)],
        );

        return $row === null ? null : self::hydrate($row);
    }

    public function find(Uuid $id): ?AccessToken
    {
        $row = $this->connection->fetchOne('SELECT ' . self::COLUMNS . ' FROM cv_identity_token WHERE id = :id', ['id' => $id]);

        return $row === null ? null : self::hydrate($row);
    }

    public function listActiveByUser(UserId $userId): array
    {
        return array_map(self::hydrate(...), $this->connection->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM cv_identity_token WHERE user_id = :user AND revoked_at IS NULL ORDER BY created_at DESC, id DESC LIMIT 500',
            ['user' => $userId],
        ));
    }

    public function listAllByUser(UserId $userId): array
    {
        return array_map(self::hydrate(...), $this->connection->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM cv_identity_token WHERE user_id = :user ORDER BY created_at DESC, id DESC LIMIT 1000',
            ['user' => $userId],
        ));
    }

    public function revoke(Uuid $id, \DateTimeImmutable $now): bool
    {
        return $this->connection->execute(
            'UPDATE cv_identity_token SET revoked_at = CAST(:now AS timestamptz) WHERE id = :id AND revoked_at IS NULL',
            ['id' => $id, 'now' => Timestamp::toSql($now)],
        ) === 1;
    }

    public function revokeAllByUser(UserId $userId, \DateTimeImmutable $now): int
    {
        return $this->connection->execute(
            'UPDATE cv_identity_token SET revoked_at = CAST(:now AS timestamptz) WHERE user_id = :user AND revoked_at IS NULL',
            ['user' => $userId, 'now' => Timestamp::toSql($now)],
        );
    }

    public function touchLastUsed(Uuid $id, \DateTimeImmutable $now, int $minInterval): bool
    {
        return $this->connection->execute(
            'UPDATE cv_identity_token SET last_used_at = CAST(:now AS timestamptz)
              WHERE id = :id AND (last_used_at IS NULL OR last_used_at <= CAST(:threshold AS timestamptz))',
            ['id' => $id, 'now' => Timestamp::toSql($now), 'threshold' => Timestamp::toSql($now->modify(sprintf('-%d seconds', $minInterval)))],
        ) === 1;
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private static function hydrate(array $row): AccessToken
    {
        $permissions = null;
        if ($row['permissions'] !== null) {
            $decoded = json_decode((string) $row['permissions'], true, 8, JSON_THROW_ON_ERROR);
            if (!is_array($decoded) || !array_is_list($decoded)) {
                throw new \UnexpectedValueException('Invalid permission list in the database.');
            }
            $permissions = array_map(static fn(mixed $p): string => is_string($p) ? $p : throw new \UnexpectedValueException('Invalid permission in the database.'), $decoded);
        }

        return new AccessToken(
            Uuid::parse((string) $row['id']),
            UserId::tryFromString((string) $row['user_id']) ?? throw new \UnexpectedValueException('Invalid user ID in the database.'),
            (string) $row['name'],
            (string) $row['prefix'],
            $permissions,
            Timestamp::fromSql((string) $row['created_at']),
            Timestamp::fromSql((string) $row['expires_at']),
            Timestamp::fromNullableSql($row['last_used_at']),
            Timestamp::fromNullableSql($row['revoked_at']),
        );
    }
}
