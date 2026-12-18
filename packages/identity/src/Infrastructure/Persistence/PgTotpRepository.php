<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Infrastructure\Persistence;

use ChartaVacua\Database\Connection;
use ChartaVacua\Identity\Domain\Mfa\TotpEnrolment;
use ChartaVacua\Identity\Domain\Mfa\TotpRepository;
use ChartaVacua\Identity\Domain\User\UserId;

/**
 * PostgreSQL implementation of {@see TotpRepository} for `cv_identity_mfa_totp`.
 * The ciphertext travels as hex text and `decode()`/`encode()`, so no byte is lost in a text parameter.
 */
final class PgTotpRepository implements TotpRepository
{
    private const string COLUMNS = "user_id, encode(secret_ciphertext, 'hex') AS secret_ciphertext, key_id, confirmed_at, last_used_step, created_at";

    public function __construct(private readonly Connection $connection) {}

    public function find(UserId $userId): ?TotpEnrolment
    {
        $row = $this->connection->fetchOne('SELECT ' . self::COLUMNS . ' FROM cv_identity_mfa_totp WHERE user_id = :user', ['user' => $userId]);

        return $row === null ? null : self::hydrate($row);
    }

    public function findForUpdate(UserId $userId): ?TotpEnrolment
    {
        $row = $this->connection->fetchOne('SELECT ' . self::COLUMNS . ' FROM cv_identity_mfa_totp WHERE user_id = :user FOR UPDATE', ['user' => $userId]);

        return $row === null ? null : self::hydrate($row);
    }

    public function startPending(UserId $userId, string $ciphertext, int $keyId, \DateTimeImmutable $now): bool
    {
        // The conditional upsert is atomic: a confirmed enrolment is never overwritten, even by a concurrent request.
        return $this->connection->execute(
            "INSERT INTO cv_identity_mfa_totp (user_id, secret_ciphertext, key_id, created_at)
             VALUES (:user, decode(:cipher, 'hex'), :key, CAST(:now AS timestamptz))
             ON CONFLICT (user_id) DO UPDATE
                SET secret_ciphertext = EXCLUDED.secret_ciphertext, key_id = EXCLUDED.key_id, created_at = EXCLUDED.created_at
              WHERE cv_identity_mfa_totp.confirmed_at IS NULL",
            ['user' => $userId, 'cipher' => bin2hex($ciphertext), 'key' => $keyId, 'now' => Timestamp::toSql($now)],
        ) === 1;
    }

    public function confirm(UserId $userId, \DateTimeImmutable $now, int $step): bool
    {
        return $this->connection->execute(
            'UPDATE cv_identity_mfa_totp SET confirmed_at = CAST(:now AS timestamptz), last_used_step = :step WHERE user_id = :user AND confirmed_at IS NULL',
            ['user' => $userId, 'now' => Timestamp::toSql($now), 'step' => $step],
        ) === 1;
    }

    public function advanceStep(UserId $userId, int $step): bool
    {
        return $this->connection->execute(
            'UPDATE cv_identity_mfa_totp SET last_used_step = :step
              WHERE user_id = :user AND confirmed_at IS NOT NULL AND (last_used_step IS NULL OR last_used_step < :step)',
            ['user' => $userId, 'step' => $step],
        ) === 1;
    }

    public function delete(UserId $userId): bool
    {
        return $this->connection->execute('DELETE FROM cv_identity_mfa_totp WHERE user_id = :user', ['user' => $userId]) === 1;
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private static function hydrate(array $row): TotpEnrolment
    {
        $step = $row['last_used_step'];

        return new TotpEnrolment(
            UserId::tryFromString((string) $row['user_id']) ?? throw new \UnexpectedValueException('Invalid user ID in the database.'),
            (string) hex2bin((string) $row['secret_ciphertext']),
            (int) $row['key_id'],
            Timestamp::fromNullableSql($row['confirmed_at']),
            $step === null ? null : (int) $step,
            Timestamp::fromSql((string) $row['created_at']),
        );
    }
}
