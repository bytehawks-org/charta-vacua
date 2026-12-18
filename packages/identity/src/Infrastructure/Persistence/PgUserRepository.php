<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Infrastructure\Persistence;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\DatabaseException;
use ChartaVacua\Identity\Domain\User\Email;
use ChartaVacua\Identity\Domain\User\User;
use ChartaVacua\Identity\Domain\User\UserId;
use ChartaVacua\Identity\Domain\User\UserRepository;
use ChartaVacua\Identity\Domain\User\Username;
use ChartaVacua\Identity\Domain\User\UserStatus;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;

/**
 * PostgreSQL implementation of {@see UserRepository} for `cv_identity_user`.
 *
 * Every statement is a constant string with bound values. Unique violations
 * are found with `ON CONFLICT DO NOTHING` and a follow-up query, because a
 * failed statement would abort the transaction (same approach as the content module).
 */
final class PgUserRepository implements UserRepository
{
    private const string COLUMNS = 'id, username, email, display_name, status, password_hash, password_changed_at, created_at, updated_at, last_login_at';

    public function __construct(private readonly Connection $connection) {}

    public function insert(User $user): void
    {
        $row = $this->connection->fetchOne(
            'INSERT INTO cv_identity_user (id, username, email, display_name, status, password_hash, password_changed_at, created_at, updated_at)
             VALUES (:id, :username, :email, :display, :status, :hash, CAST(:changed AS timestamptz), CAST(:created AS timestamptz), CAST(:updated AS timestamptz))
             ON CONFLICT DO NOTHING
             RETURNING id',
            [
                'id' => $user->id,
                'username' => $user->username->value,
                'email' => $user->email?->value,
                'display' => $user->displayName,
                'status' => $user->status->value,
                'hash' => $user->passwordHash(),
                'changed' => $user->passwordChangedAt === null ? null : Timestamp::toSql($user->passwordChangedAt),
                'created' => Timestamp::toSql($user->createdAt),
                'updated' => Timestamp::toSql($user->updatedAt),
            ],
        );
        if ($row !== null) {
            return;
        }

        $taken = $this->connection->fetchOne('SELECT 1 AS found FROM cv_identity_user WHERE username = :username', ['username' => $user->username->value]);
        if ($taken !== null) {
            throw new IdentityException(IdentityErrorCode::UserUsernameTaken, 'The username is already used.');
        }

        throw new IdentityException(IdentityErrorCode::UserEmailTaken, 'The email address is already used.');
    }

    public function find(UserId $id): ?User
    {
        $row = $this->connection->fetchOne('SELECT ' . self::COLUMNS . ' FROM cv_identity_user WHERE id = :id', ['id' => $id]);

        return $row === null ? null : self::hydrate($row);
    }

    public function findByUsername(Username $username): ?User
    {
        $row = $this->connection->fetchOne('SELECT ' . self::COLUMNS . ' FROM cv_identity_user WHERE username = :username', ['username' => $username->value]);

        return $row === null ? null : self::hydrate($row);
    }

    public function findForUpdate(UserId $id): ?User
    {
        $row = $this->connection->fetchOne('SELECT ' . self::COLUMNS . ' FROM cv_identity_user WHERE id = :id FOR UPDATE', ['id' => $id]);

        return $row === null ? null : self::hydrate($row);
    }

    public function list(int $limit): array
    {
        $rows = $this->connection->fetchAll('SELECT ' . self::COLUMNS . ' FROM cv_identity_user ORDER BY username LIMIT :limit', ['limit' => $limit]);

        return array_map(self::hydrate(...), $rows);
    }

    public function page(?UserStatus $status, ?string $usernamePrefix, ?string $after, int $limit): array
    {
        $rows = $this->connection->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM cv_identity_user
              WHERE (CAST(:status AS text) IS NULL OR status = CAST(:status AS text))
                AND (CAST(:prefix AS text) IS NULL OR starts_with(username, CAST(:prefix AS text)))
                AND (CAST(:after AS text) IS NULL OR username > CAST(:after AS text))
              ORDER BY username LIMIT :limit',
            ['status' => $status?->value, 'prefix' => $usernamePrefix, 'after' => $after, 'limit' => $limit],
        );

        return array_map(self::hydrate(...), $rows);
    }

    public function updateProfile(UserId $id, string $displayName, ?Email $email, \DateTimeImmutable $now): bool
    {
        if ($email !== null) {
            $taken = $this->connection->fetchOne('SELECT 1 AS found FROM cv_identity_user WHERE email = :email AND id <> :id', ['email' => $email->value, 'id' => $id]);
            if ($taken !== null) {
                throw new IdentityException(IdentityErrorCode::UserEmailTaken, 'The email address is already used.');
            }
        }

        // The pre-check above does not close the race with a concurrent request: the unique index decides. Only the email
        // constraint can fail here (the ID and the username do not change), so SQLSTATE 23505 means `email_taken`.
        // The failed statement aborts the transaction; the exception rolls it back.
        try {
            return $this->connection->execute(
                'UPDATE cv_identity_user SET display_name = :display, email = :email, updated_at = CAST(:now AS timestamptz) WHERE id = :id',
                ['id' => $id, 'display' => $displayName, 'email' => $email?->value, 'now' => Timestamp::toSql($now)],
            ) === 1;
        } catch (DatabaseException $e) {
            if ($e->sqlState === '23505') {
                throw new IdentityException(IdentityErrorCode::UserEmailTaken, 'The email address is already used.', previous: $e);
            }

            throw $e;
        }
    }

    public function enable(UserId $id, \DateTimeImmutable $now): bool
    {
        return $this->connection->execute(
            "UPDATE cv_identity_user SET status = 'active', updated_at = CAST(:now AS timestamptz) WHERE id = :id",
            ['id' => $id, 'now' => Timestamp::toSql($now)],
        ) === 1;
    }

    public function setPasswordHash(UserId $id, string $hash, \DateTimeImmutable $now): bool
    {
        return $this->connection->execute(
            'UPDATE cv_identity_user SET password_hash = :hash, password_changed_at = CAST(:now AS timestamptz), updated_at = CAST(:now AS timestamptz) WHERE id = :id',
            ['id' => $id, 'hash' => $hash, 'now' => Timestamp::toSql($now)],
        ) === 1;
    }

    public function disable(UserId $id, \DateTimeImmutable $now): bool
    {
        return $this->connection->execute(
            "UPDATE cv_identity_user SET status = 'disabled', updated_at = CAST(:now AS timestamptz) WHERE id = :id",
            ['id' => $id, 'now' => Timestamp::toSql($now)],
        ) === 1;
    }

    public function recordLogin(UserId $id, \DateTimeImmutable $now, ?string $newHash): bool
    {
        return $this->connection->execute(
            'UPDATE cv_identity_user SET last_login_at = CAST(:now AS timestamptz), password_hash = COALESCE(:hash, password_hash) WHERE id = :id',
            ['id' => $id, 'now' => Timestamp::toSql($now), 'hash' => $newHash],
        ) === 1;
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private static function hydrate(array $row): User
    {
        $id = UserId::tryFromString((string) $row['id']) ?? throw new \UnexpectedValueException('Invalid user ID in the database.');

        return new User(
            $id,
            Username::of((string) $row['username']),
            $row['email'] === null ? null : Email::of((string) $row['email']),
            (string) $row['display_name'],
            UserStatus::from((string) $row['status']),
            $row['password_hash'] === null ? null : (string) $row['password_hash'],
            Timestamp::fromNullableSql($row['password_changed_at']),
            Timestamp::fromSql((string) $row['created_at']),
            Timestamp::fromSql((string) $row['updated_at']),
            Timestamp::fromNullableSql($row['last_login_at']),
        );
    }
}
