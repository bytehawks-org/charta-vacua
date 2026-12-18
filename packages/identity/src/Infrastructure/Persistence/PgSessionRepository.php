<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Infrastructure\Persistence;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Domain\Session\Session;
use ChartaVacua\Identity\Domain\Session\SessionRepository;
use ChartaVacua\Identity\Domain\Session\SessionState;
use ChartaVacua\Identity\Domain\User\UserId;

/**
 * PostgreSQL implementation of {@see SessionRepository} for `cv_identity_session`.
 * Binary values (hash, CSRF token) travel as hex text and `decode()`/`encode()`, so no byte is lost in a text parameter.
 */
final class PgSessionRepository implements SessionRepository
{
    public function __construct(private readonly Connection $connection) {}

    public function insert(Session $session, string $tokenHash): void
    {
        $this->connection->execute(
            "INSERT INTO cv_identity_session (id, token_hash, user_id, csrf_token, state, created_at, last_seen_at, authenticated_at, idle_expires_at, absolute_expires_at)
             VALUES (:id, decode(:hash, 'hex'), :user, decode(:csrf, 'hex'), :state, CAST(:created AS timestamptz), CAST(:seen AS timestamptz), CAST(:authenticated AS timestamptz), CAST(:idle AS timestamptz), CAST(:absolute AS timestamptz))",
            [
                'id' => $session->id,
                'hash' => bin2hex($tokenHash),
                'user' => $session->userId,
                'csrf' => bin2hex($session->csrfBytes()),
                'state' => $session->state->value,
                'created' => Timestamp::toSql($session->createdAt),
                'seen' => Timestamp::toSql($session->lastSeenAt),
                'authenticated' => Timestamp::toSql($session->authenticatedAt),
                'idle' => Timestamp::toSql($session->idleExpiresAt),
                'absolute' => Timestamp::toSql($session->absoluteExpiresAt),
            ],
        );
    }

    public function findByTokenHash(string $tokenHash): ?Session
    {
        $row = $this->connection->fetchOne(
            "SELECT id, user_id, encode(csrf_token, 'hex') AS csrf_token, state, created_at, last_seen_at, authenticated_at, idle_expires_at, absolute_expires_at
               FROM cv_identity_session
              WHERE token_hash = decode(:hash, 'hex')",
            ['hash' => bin2hex($tokenHash)],
        );
        if ($row === null) {
            return null;
        }

        return new Session(
            Uuid::parse((string) $row['id']),
            UserId::tryFromString((string) $row['user_id']) ?? throw new \UnexpectedValueException('Invalid user ID in the database.'),
            (string) hex2bin((string) $row['csrf_token']),
            SessionState::from((string) $row['state']),
            Timestamp::fromSql((string) $row['created_at']),
            Timestamp::fromSql((string) $row['last_seen_at']),
            Timestamp::fromSql((string) $row['authenticated_at']),
            Timestamp::fromSql((string) $row['idle_expires_at']),
            Timestamp::fromSql((string) $row['absolute_expires_at']),
        );
    }

    public function touch(Uuid $id, \DateTimeImmutable $lastSeen, \DateTimeImmutable $idleExpires): void
    {
        $this->connection->execute(
            'UPDATE cv_identity_session SET last_seen_at = CAST(:seen AS timestamptz), idle_expires_at = CAST(:idle AS timestamptz) WHERE id = :id',
            ['id' => $id, 'seen' => Timestamp::toSql($lastSeen), 'idle' => Timestamp::toSql($idleExpires)],
        );
    }

    public function delete(Uuid $id): bool
    {
        return $this->connection->execute('DELETE FROM cv_identity_session WHERE id = :id', ['id' => $id]) === 1;
    }

    public function deleteByUser(UserId $userId): int
    {
        return $this->connection->execute('DELETE FROM cv_identity_session WHERE user_id = :user', ['user' => $userId]);
    }

    public function deleteByUserExcept(UserId $userId, Uuid $keep): int
    {
        return $this->connection->execute('DELETE FROM cv_identity_session WHERE user_id = :user AND id <> :keep', ['user' => $userId, 'keep' => $keep]);
    }

    public function deleteExpired(\DateTimeImmutable $now): int
    {
        return $this->connection->execute(
            'DELETE FROM cv_identity_session WHERE idle_expires_at <= CAST(:now AS timestamptz) OR absolute_expires_at <= CAST(:now AS timestamptz)',
            ['now' => Timestamp::toSql($now)],
        );
    }
}
