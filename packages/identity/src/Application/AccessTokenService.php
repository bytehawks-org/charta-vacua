<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Audit\AuditActor;
use ChartaVacua\Identity\Audit\AuditRecorder;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Domain\Token\AccessToken;
use ChartaVacua\Identity\Domain\Token\TokenSecret;
use ChartaVacua\Identity\Domain\User\Username;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Kernel\Clock\Clock;

/**
 * Personal access token use cases (ADR-025 section 5).
 *
 * The own-token methods ({@see self::issue()}, {@see self::listOwn()}, {@see self::revokeOwn()}) apply
 * {@see RecentAuthentication} first, then act on the tokens of the principal only: another user's token is
 * reported as not found. The operator methods serve the CLI, where shell access is the trust boundary.
 *
 * Expiry: required; default {@see self::DEFAULT_DAYS} days, at most `identity.token.max_days`. Given as a number
 * of days or as a date, not both. Permissions are checked by format only (`<module>.<resource>.<action>`);
 * the {@see \ChartaVacua\Identity\Authz\Authorizer} intersects them with the user's current permissions at each check.
 *
 * Errors carry the field name in the context (`field`), never a submitted value.
 */
final readonly class AccessTokenService
{
    public const int DEFAULT_DAYS = 90;
    public const int MAX_PERMISSIONS = 100;
    private const string PERMISSION_FORMAT = '/\A[a-z][a-z0-9_]{0,31}\.[a-z][a-z0-9_]{0,63}\.[a-z][a-z0-9_]{0,63}\z/D';

    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepositoryFactory $repositories,
        private RecentAuthentication $recent,
        private Clock $clock,
        private int $maxDays,
        private AuditRecorder $audit,
    ) {
        if ($maxDays < 1) {
            throw new \InvalidArgumentException('The maximum token lifetime must be positive.');
        }
    }

    /**
     * @param list<string>|null $permissions
     *
     * @throws IdentityException `identity.auth.reauthentication_required`, `identity.token.invalid_name`,
     *                           `identity.token.invalid_expiry`, `identity.token.invalid_permission`
     */
    public function issue(Principal $actor, string $name, ?int $days, ?\DateTimeImmutable $expiresAt, ?array $permissions): IssuedAccessToken
    {
        $this->recent->assert($actor);
        $now = $this->clock->now();
        $name = self::validName($name);
        $expires = $this->expiry($now, $days, $expiresAt);
        $permissions = self::validPermissions($permissions);

        $value = TokenSecret::generate();
        $token = new AccessToken(Uuid::generate(), $actor->userId, $name, TokenSecret::prefix($value), $permissions, $now, $expires, null, null);
        $this->transactions->run(function (Connection $connection) use ($token, $value, $actor, $name, $permissions, $expires): void {
            $this->repositories->create($connection)->tokens->insert($token, TokenSecret::hash($value));
            $this->audit->record($connection, AuditActor::fromPrincipal($actor), 'identity.token.create', 'token', $token->id->toString(), details: [
                'name' => $name,
                'permissions' => $permissions,
                'expiresAt' => $expires->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            ]);
        });

        return new IssuedAccessToken($token, $value);
    }

    /**
     * Tokens of the principal that are not revoked.
     *
     * @return list<AccessToken>
     *
     * @throws IdentityException `identity.auth.reauthentication_required`
     */
    public function listOwn(Principal $actor): array
    {
        $this->recent->assert($actor);

        return $this->transactions->run(fn(Connection $connection): array => $this->repositories->create($connection)->tokens->listActiveByUser($actor->userId));
    }

    /**
     * Revokes an own token. Revoking an already revoked own token succeeds.
     *
     * @throws IdentityException `identity.auth.reauthentication_required`, `identity.token.not_found` (also for a token of another user)
     */
    public function revokeOwn(Principal $actor, Uuid $id): void
    {
        $this->recent->assert($actor);
        $now = $this->clock->now();
        $this->transactions->run(function (Connection $connection) use ($actor, $id, $now): void {
            $tokens = $this->repositories->create($connection)->tokens;
            $token = $tokens->find($id);
            if ($token === null || !$token->userId->equals($actor->userId)) {
                throw new IdentityException(IdentityErrorCode::TokenNotFound, 'The token does not exist.');
            }
            $tokens->revoke($id, $now);
            $this->audit->record($connection, AuditActor::fromPrincipal($actor), 'identity.token.revoke', 'token', $id->toString());
        });
    }

    /**
     * Operator view: every token of a user, revoked ones included.
     *
     * @return list<AccessToken>
     *
     * @throws IdentityException `identity.user.not_found`
     */
    public function listForUsername(string $username): array
    {
        $name = Username::of($username);

        return $this->transactions->run(function (Connection $connection) use ($name): array {
            $repositories = $this->repositories->create($connection);
            $user = $repositories->users->findByUsername($name) ?? throw new IdentityException(IdentityErrorCode::UserNotFound, 'The user does not exist.');

            return $repositories->tokens->listAllByUser($user->id);
        });
    }

    /**
     * Operator recovery: revokes any token by ID.
     *
     * @throws IdentityException `identity.token.not_found`
     */
    public function revokeById(Uuid $id): void
    {
        $now = $this->clock->now();
        $this->transactions->run(function (Connection $connection) use ($id, $now): void {
            $tokens = $this->repositories->create($connection)->tokens;
            if ($tokens->find($id) === null) {
                throw new IdentityException(IdentityErrorCode::TokenNotFound, 'The token does not exist.');
            }
            $tokens->revoke($id, $now);
            $this->audit->record($connection, AuditActor::cli(), 'identity.token.revoke', 'token', $id->toString());
        });
    }

    private static function validName(string $name): string
    {
        $name = trim($name);
        $length = preg_match('//u', $name) === 1 ? mb_strlen($name) : 0;
        if ($length < 1 || $length > 100 || preg_match('/[\p{Cc}\p{Cf}]/u', $name) === 1) {
            throw new IdentityException(IdentityErrorCode::TokenInvalidName, 'The token name is not valid.', ['field' => 'name']);
        }

        return $name;
    }

    private function expiry(\DateTimeImmutable $now, ?int $days, ?\DateTimeImmutable $at): \DateTimeImmutable
    {
        $limit = $now->modify(sprintf('+%d days', $this->maxDays));
        if ($days !== null && $at !== null) {
            throw new IdentityException(IdentityErrorCode::TokenInvalidExpiry, 'Give the expiry as days or as a date, not both.', ['field' => 'expiresAt']);
        }
        if ($at !== null) {
            if ($at <= $now || $at > $limit) {
                throw new IdentityException(IdentityErrorCode::TokenInvalidExpiry, 'The expiry date is out of range.', ['field' => 'expiresAt']);
            }

            return $at;
        }
        $days ??= min(self::DEFAULT_DAYS, $this->maxDays);
        if ($days < 1 || $days > $this->maxDays) {
            throw new IdentityException(IdentityErrorCode::TokenInvalidExpiry, 'The expiry is out of range.', ['field' => 'expiresInDays']);
        }

        return $now->modify(sprintf('+%d days', $days));
    }

    /**
     * @param list<string>|null $permissions
     *
     * @return list<string>|null sorted, without duplicates
     */
    private static function validPermissions(?array $permissions): ?array
    {
        if ($permissions === null) {
            return null;
        }
        $unique = array_values(array_unique($permissions));
        if (count($unique) > self::MAX_PERMISSIONS) {
            throw new IdentityException(IdentityErrorCode::TokenInvalidPermission, 'Too many permissions.', ['field' => 'permissions']);
        }
        foreach ($unique as $permission) {
            if (preg_match(self::PERMISSION_FORMAT, $permission) !== 1) {
                throw new IdentityException(IdentityErrorCode::TokenInvalidPermission, 'A permission string is not valid.', ['field' => 'permissions']);
            }
        }
        sort($unique);

        return $unique;
    }
}
