<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Domain\Session\IssuedSession;
use ChartaVacua\Identity\Domain\Session\Session;
use ChartaVacua\Identity\Domain\Session\SessionLookup;
use ChartaVacua\Identity\Domain\Session\SessionState;
use ChartaVacua\Identity\Domain\User\UserId;
use ChartaVacua\Kernel\Clock\Clock;

/**
 * Server-side sessions (ADR-025 section 3): create, rotate, validate, end.
 *
 * - The raw token is 32 random bytes as base64url without padding. Only its SHA-256 is stored,
 *   so a database read does not give a usable cookie. The format is checked before any query.
 * - Two lifetimes: the idle expiry moves forward on use (but never past the absolute expiry);
 *   the absolute expiry is fixed when the session starts. An expired session is deleted when it is met.
 * - To limit writes, activity is stored only when the last stored activity is older than
 *   {@see self::TOUCH_INTERVAL} seconds.
 * - A session in the `mfa_pending` state lives {@see self::MFA_PENDING_SECONDS} seconds at most, whatever the idle and absolute settings.
 * - Rotation is "start a new session and delete the old one" in one transaction. A new session starts with
 *   new lifetimes and `authenticated_at` = now, because rotation follows a fresh proof (login, MFA, password change).
 *
 * All time comes from the injected clock. Every method owns its transaction and joins an outer one.
 */
final readonly class SessionService
{
    /** Seconds between two stored activity updates of one session. */
    public const int TOUCH_INTERVAL = 60;

    /** Absolute lifetime of a session that waits for its second factor (ADR-025 section 6): five minutes, not configurable. */
    public const int MFA_PENDING_SECONDS = 300;

    private const string TOKEN_FORMAT = '/\A[A-Za-z0-9_-]{43}\z/D';

    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepositoryFactory $repositories,
        private Clock $clock,
        private int $idleMinutes,
        private int $absoluteHours,
    ) {
        if ($idleMinutes < 1 || $absoluteHours < 1) {
            throw new \InvalidArgumentException('Session lifetimes must be positive.');
        }
    }

    /**
     * Starts a session for a user, and deletes `$replaces` in the same transaction (rotation).
     *
     * @param Uuid|null $replaces the session to delete, for a rotation
     */
    public function start(UserId $userId, SessionState $state = SessionState::Active, ?Uuid $replaces = null): IssuedSession
    {
        $now = $this->clock->now();
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $absolute = $state === SessionState::MfaPending
            ? $now->modify(sprintf('+%d seconds', self::MFA_PENDING_SECONDS))
            : $now->modify(sprintf('+%d hours', $this->absoluteHours));
        $idle = min($now->modify(sprintf('+%d minutes', $this->idleMinutes)), $absolute);
        $session = new Session(
            Uuid::generate(),
            $userId,
            random_bytes(32),
            $state,
            $now,
            $now,
            $now,
            $idle,
            $absolute,
        );

        $this->transactions->run(function (Connection $connection) use ($session, $token, $replaces): void {
            $sessions = $this->repositories->create($connection)->sessions;
            if ($replaces !== null) {
                $sessions->delete($replaces);
            }
            $sessions->insert($session, hash('sha256', $token, true));
        });

        return new IssuedSession($session, $token);
    }

    /**
     * Looks a raw token up and applies the expiry rules.
     */
    public function validate(#[\SensitiveParameter] string $token): SessionLookup
    {
        if (preg_match(self::TOKEN_FORMAT, $token) !== 1) {
            return SessionLookup::unknown();
        }
        $hash = hash('sha256', $token, true);
        $now = $this->clock->now();

        return $this->transactions->run(function (Connection $connection) use ($hash, $now): SessionLookup {
            $sessions = $this->repositories->create($connection)->sessions;
            $session = $sessions->findByTokenHash($hash);
            if ($session === null) {
                return SessionLookup::unknown();
            }
            if ($session->isExpiredAt($now)) {
                $sessions->delete($session->id);

                return SessionLookup::expired();
            }
            if ($now->getTimestamp() - $session->lastSeenAt->getTimestamp() >= self::TOUCH_INTERVAL) {
                $idle = $now->modify(sprintf('+%d minutes', $this->idleMinutes));
                $idle = min($idle, $session->absoluteExpiresAt);
                $sessions->touch($session->id, $now, $idle);
                $session = $session->withActivity($now, $idle);
            }

            return SessionLookup::valid($session);
        });
    }

    /** Ends one session (logout). Ending a session that is gone is not an error. */
    public function end(Uuid $id): void
    {
        $this->transactions->run(function (Connection $connection) use ($id): void {
            $this->repositories->create($connection)->sessions->delete($id);
        });
    }

    /** Ends every session of a user (logout everywhere, disable, password reset). */
    public function endAll(UserId $userId): int
    {
        return $this->transactions->run(fn(Connection $connection): int => $this->repositories->create($connection)->sessions->deleteByUser($userId));
    }

    /** Ends every session of a user except one (password change). */
    public function endOthers(UserId $userId, Uuid $keep): int
    {
        return $this->transactions->run(fn(Connection $connection): int => $this->repositories->create($connection)->sessions->deleteByUserExcept($userId, $keep));
    }
}
