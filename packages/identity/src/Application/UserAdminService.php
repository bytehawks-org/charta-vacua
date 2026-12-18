<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Audit\AuditActor;
use ChartaVacua\Identity\Audit\AuditRecorder;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Authz\AccessDenied;
use ChartaVacua\Identity\Authz\Authorizer;
use ChartaVacua\Identity\Authz\PermissionRegistry;
use ChartaVacua\Identity\Domain\Role\Role;
use ChartaVacua\Identity\Domain\Token\AccessToken;
use ChartaVacua\Identity\Domain\User\Email;
use ChartaVacua\Identity\Domain\User\User;
use ChartaVacua\Identity\Domain\User\UserId;
use ChartaVacua\Identity\Domain\User\Username;
use ChartaVacua\Identity\Domain\User\UserStatus;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Kernel\Clock\Clock;

/**
 * User administration through the API (ADR-025 section 2, ADR-026 section 2): users, role assignments, reset tokens,
 * MFA reset and the access tokens of other users.
 *
 * Every method authorizes first, in the application layer, and records a denial (outcome `denied`) in its own
 * transaction before it rethrows {@see AccessDenied}. Each change then runs in ONE transaction with its audit row, so a
 * failed change leaves no row. The audit details hold field names and role keys only: never an email address, a
 * display name, a token or a password.
 *
 * Rules:
 *  - An administrator cannot disable the own account (`identity.user.self_disable`).
 *  - The last active administrator cannot lose the role or be disabled (`identity.role.last_admin`, {@see LastAdminGuard}).
 *  - Disabling a user ends the sessions and revokes the tokens of the user; an administrator reset ends the sessions.
 *  - Creating a user gives no password: the response carries a one-time reset token (ADR-025 section 2).
 *  - There is no optimistic locking (`If-Match`): the writes are small, field-wise and last-write-wins.
 *
 * The operator principal (CLI) passes every check. Unknown users answer `identity.user.not_found`.
 */
final readonly class UserAdminService
{
    public const string READ = 'identity.user.read';
    public const string MANAGE = 'identity.user.manage';
    public const string ROLES = 'identity.role.manage';
    public const string TOKENS = 'identity.token.manage';

    public const int DEFAULT_LIMIT = 50;
    public const int MAX_LIMIT = 200;

    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepositoryFactory $repositories,
        private Authorizer $authorizer,
        private PermissionRegistry $registry,
        private IssuePasswordResetToken $resets,
        private CredentialRevoker $revoker,
        private Clock $clock,
        private AuditRecorder $audit,
    ) {}

    /**
     * One page of users ordered by username.
     *
     * @param string|null $prefix lowercase username prefix
     * @param int|null $limit 1 to {@see self::MAX_LIMIT}, default {@see self::DEFAULT_LIMIT}
     * @param string|null $cursor opaque cursor from the previous page
     *
     * @throws AccessDenied
     * @throws IdentityException `identity.user.invalid_filter` (page size, prefix or cursor)
     */
    public function list(Principal $actor, ?UserStatus $status, ?string $prefix, ?int $limit, ?string $cursor): UserPage
    {
        $this->authorize($actor, self::READ);
        $limit ??= self::DEFAULT_LIMIT;
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new IdentityException(IdentityErrorCode::UserInvalidFilter, 'The page size is out of range.', ['field' => 'limit']);
        }
        if ($prefix !== null && preg_match('/\A[a-z0-9._-]{1,64}\z/D', $prefix) !== 1) {
            throw new IdentityException(IdentityErrorCode::UserInvalidFilter, 'The username prefix is not valid.', ['field' => 'q']);
        }
        $after = $cursor === null ? null : self::decodeCursor($cursor);

        return $this->transactions->run(function (Connection $connection) use ($status, $prefix, $after, $limit): UserPage {
            $repositories = $this->repositories->create($connection);
            $users = $repositories->users->page($status, $prefix, $after, $limit + 1);
            $more = count($users) > $limit;
            $users = array_slice($users, 0, $limit);
            $roles = $repositories->roles->rolesOfMany(array_map(static fn(User $user): UserId => $user->id, $users));
            $items = array_map(static fn(User $user): UserView => new UserView($user, $roles[$user->id->toString()] ?? [], null), $users);
            $last = $items === [] ? null : $items[array_key_last($items)]->user->username->value;

            return new UserPage($items, $more && $last !== null ? self::encodeCursor($last) : null);
        });
    }

    /**
     * @throws AccessDenied
     * @throws IdentityException `identity.user.not_found`
     */
    public function get(Principal $actor, UserId $id): UserView
    {
        $this->authorize($actor, self::READ);

        return $this->transactions->run(fn(Connection $connection): UserView => $this->view($this->repositories->create($connection), $id, true));
    }

    /**
     * The roles with their permissions and label keys (needs `identity.user.read`: the list is no secret and the
     * Studio needs it to show a role picker to whoever can read users).
     *
     * @return list<RoleOverview>
     *
     * @throws AccessDenied
     */
    public function roles(Principal $actor): array
    {
        $this->authorize($actor, self::READ);

        return $this->transactions->run(function (Connection $connection): array {
            $overviews = [];
            foreach ($this->repositories->create($connection)->roles->list() as $role) {
                $overviews[] = new RoleOverview($role, array_values(array_filter($role->permissions, fn(string $permission): bool => !$this->registry->isActive($permission))));
            }

            return $overviews;
        });
    }

    /**
     * Label message key of a permission, or null when no active module declares it.
     */
    public function permissionLabelKey(string $permission): ?string
    {
        return $this->registry->get($permission)?->labelKey;
    }

    /**
     * Creates an active user without a password and returns a one-time reset token. Roles need `identity.role.manage` too.
     *
     * @param list<string> $roles role keys
     *
     * @throws AccessDenied
     * @throws IdentityException invalid fields, `identity.user.username_taken`, `identity.user.email_taken`, `identity.role.unknown`
     */
    public function create(Principal $actor, string $username, ?string $email, ?string $displayName, array $roles): CreatedUser
    {
        $this->authorize($actor, self::MANAGE);
        if ($roles !== []) {
            $this->authorize($actor, self::ROLES);
        }
        $name = Username::of($username);
        $address = $email === null ? null : Email::of($email);
        $display = $displayName === null ? $name->value : CreateUser::validDisplayName($displayName);
        $roles = array_values(array_unique($roles));
        sort($roles);
        $now = $this->clock->now();
        $user = new User(UserId::generate(), $name, $address, $display, UserStatus::Active, null, null, $now, $now, null);

        $token = $this->transactions->run(function (Connection $connection) use ($user, $roles, $actor, $now): IssuedResetToken {
            $repositories = $this->repositories->create($connection);
            self::requireRoles($repositories, $roles);
            $repositories->users->insert($user);
            foreach ($roles as $role) {
                $repositories->roles->grant($user->id, $role, $now);
            }
            $this->audit->record($connection, AuditActor::fromPrincipal($actor), 'identity.user.create', 'user', $user->id->toString(), details: ['roles' => $roles]);

            return $this->resets->issueFor($connection, $user, self::issuer($actor), AuditActor::fromPrincipal($actor));
        });

        return new CreatedUser(new UserView($user, $roles, false), $token);
    }

    /**
     * Changes the profile and/or the status. A null argument means "not given", except `$clearEmail`.
     *
     * @param bool $setEmail true when the request names the email (a null `$email` then clears it)
     * @param UserStatus|null $status `Disabled` ends the sessions and revokes the tokens; `Active` re-enables
     *
     * @throws AccessDenied
     * @throws IdentityException `identity.user.not_found`, `identity.user.self_disable`, `identity.role.last_admin`, invalid fields, `identity.user.email_taken`
     */
    public function update(Principal $actor, UserId $id, ?string $displayName, bool $setEmail, ?string $email, ?UserStatus $status): UserView
    {
        $this->authorize($actor, self::MANAGE);
        $display = $displayName === null ? null : CreateUser::validDisplayName($displayName);
        $address = $email === null ? null : Email::of($email);
        $now = $this->clock->now();
        $auditActor = AuditActor::fromPrincipal($actor);

        return $this->transactions->run(function (Connection $connection) use ($actor, $auditActor, $id, $display, $setEmail, $address, $status, $now): UserView {
            $repositories = $this->repositories->create($connection);
            $user = $repositories->users->findForUpdate($id) ?? throw self::notFound();

            $fields = [];
            if ($display !== null && $display !== $user->displayName) {
                $fields[] = 'displayName';
            }
            if ($setEmail && $address?->value !== $user->email?->value) {
                $fields[] = 'email';
            }
            if ($fields !== []) {
                $repositories->users->updateProfile($id, $display ?? $user->displayName, $setEmail ? $address : $user->email, $now);
                $this->audit->record($connection, $auditActor, 'identity.user.update', 'user', $id->toString(), details: ['fields' => $fields]);
            }

            if ($status === UserStatus::Disabled) {
                if (!$actor->isOperator() && $actor->userId->equals($id)) {
                    throw new IdentityException(IdentityErrorCode::UserSelfDisable, 'An administrator cannot disable the own account.');
                }
                if ($user->isActive()) {
                    LastAdminGuard::assertMayLoseAdmin($repositories, $id);
                }
                $repositories->users->disable($id, $now);
                $this->revoker->revokeAll($connection, $id);
                $this->audit->record($connection, $auditActor, 'identity.user.disable', 'user', $id->toString());
            } elseif ($status === UserStatus::Active && !$user->isActive()) {
                $repositories->users->enable($id, $now);
                $this->audit->record($connection, $auditActor, 'identity.user.enable', 'user', $id->toString());
            }

            return $this->view($repositories, $id, true);
        });
    }

    /**
     * Issues a one-time reset token and ends the sessions of the user.
     *
     * @throws AccessDenied
     * @throws IdentityException `identity.user.not_found`, `identity.user.disabled`
     */
    public function issueResetToken(Principal $actor, UserId $id): IssuedResetToken
    {
        $this->authorize($actor, self::MANAGE);

        return $this->transactions->run(function (Connection $connection) use ($actor, $id): IssuedResetToken {
            $repositories = $this->repositories->create($connection);
            $user = $repositories->users->findForUpdate($id) ?? throw self::notFound();
            $token = $this->resets->issueFor($connection, $user, self::issuer($actor), AuditActor::fromPrincipal($actor));
            $this->revoker->revokeSessions($connection, $id);

            return $token;
        });
    }

    /**
     * Replaces the roles of a user with the given list.
     *
     * @param list<string> $roles role keys
     *
     * @throws AccessDenied
     * @throws IdentityException `identity.user.not_found`, `identity.role.unknown`, `identity.role.last_admin`
     */
    public function setRoles(Principal $actor, UserId $id, array $roles): UserView
    {
        $this->authorize($actor, self::ROLES);
        $roles = array_values(array_unique($roles));
        sort($roles);
        $now = $this->clock->now();
        $auditActor = AuditActor::fromPrincipal($actor);

        return $this->transactions->run(function (Connection $connection) use ($id, $roles, $now, $auditActor): UserView {
            $repositories = $this->repositories->create($connection);
            $user = $repositories->users->findForUpdate($id) ?? throw self::notFound();
            self::requireRoles($repositories, $roles);

            $current = $repositories->roles->rolesOf($id);
            $remove = array_values(array_diff($current, $roles));
            $add = array_values(array_diff($roles, $current));
            if (in_array(Role::ADMIN, $remove, true) && $user->isActive()) {
                LastAdminGuard::assertMayLoseAdmin($repositories, $id);
            }
            foreach ($remove as $role) {
                $repositories->roles->revoke($id, $role);
                $this->audit->record($connection, $auditActor, 'identity.role.revoke', 'user', $id->toString(), details: ['role' => $role]);
            }
            foreach ($add as $role) {
                $repositories->roles->grant($id, $role, $now);
                $this->audit->record($connection, $auditActor, 'identity.role.grant', 'user', $id->toString(), details: ['role' => $role]);
            }

            return $this->view($repositories, $id, true);
        });
    }

    /**
     * Deletes the TOTP secret and the recovery codes of a user and ends the sessions (like `user:mfa:reset`).
     *
     * @return bool true when the user had multi-factor authentication data
     *
     * @throws AccessDenied
     * @throws IdentityException `identity.user.not_found`
     */
    public function resetMfa(Principal $actor, UserId $id): bool
    {
        $this->authorize($actor, self::MANAGE);

        return $this->transactions->run(function (Connection $connection) use ($actor, $id): bool {
            $repositories = $this->repositories->create($connection);
            $repositories->users->findForUpdate($id) ?? throw self::notFound();
            $had = $repositories->totp->delete($id);
            $repositories->recoveryCodes->deleteByUser($id);
            $this->revoker->revokeSessions($connection, $id);
            $this->audit->record($connection, AuditActor::fromPrincipal($actor), 'identity.mfa.reset', 'user', $id->toString(), details: ['hadMfa' => $had]);

            return $had;
        });
    }

    /**
     * Every access token of a user, revoked ones included. No secret is stored, so none can be shown.
     *
     * @return list<AccessToken>
     *
     * @throws AccessDenied
     * @throws IdentityException `identity.user.not_found`
     */
    public function listTokens(Principal $actor, UserId $id): array
    {
        $this->authorize($actor, self::TOKENS);

        return $this->transactions->run(function (Connection $connection) use ($id): array {
            $repositories = $this->repositories->create($connection);
            $repositories->users->find($id) ?? throw self::notFound();

            return $repositories->tokens->listAllByUser($id);
        });
    }

    /**
     * Revokes a token of the given user. A token of another user is reported as not found.
     *
     * @throws AccessDenied
     * @throws IdentityException `identity.user.not_found`, `identity.token.not_found`
     */
    public function revokeToken(Principal $actor, UserId $id, Uuid $tokenId): void
    {
        $this->authorize($actor, self::TOKENS);
        $now = $this->clock->now();

        $this->transactions->run(function (Connection $connection) use ($actor, $id, $tokenId, $now): void {
            $repositories = $this->repositories->create($connection);
            $repositories->users->find($id) ?? throw self::notFound();
            $token = $repositories->tokens->find($tokenId);
            if ($token === null || !$token->userId->equals($id)) {
                throw new IdentityException(IdentityErrorCode::TokenNotFound, 'The token does not exist.');
            }
            $repositories->tokens->revoke($tokenId, $now);
            $this->audit->record($connection, AuditActor::fromPrincipal($actor), 'identity.token.revoke', 'token', $tokenId->toString(), details: ['userId' => $id->toString()]);
        });
    }

    /**
     * Checks a permission and records a denial in its own transaction, before any transaction of the use case.
     * The API calls it before it reads the body, so a caller without permission gets 403 and never a validation error.
     * The operations check again; the authorizer caches per principal.
     *
     * @throws AccessDenied
     */
    public function authorize(Principal $actor, string $permission): void
    {
        try {
            $this->authorizer->authorize($actor, $permission);
        } catch (AccessDenied $denied) {
            $this->audit->denied($actor, $denied);

            throw $denied;
        }
    }

    private function view(IdentityRepositories $repositories, UserId $id, bool $withMfa): UserView
    {
        $user = $repositories->users->find($id) ?? throw self::notFound();

        return new UserView($user, $repositories->roles->rolesOf($id), $withMfa ? $repositories->totp->find($id)?->isConfirmed() === true : null);
    }

    /**
     * @param list<string> $roles
     *
     * @throws IdentityException `identity.role.unknown`
     */
    private static function requireRoles(IdentityRepositories $repositories, array $roles): void
    {
        foreach ($roles as $role) {
            if (!Role::isValidKey($role) || $repositories->roles->find($role) === null) {
                throw new IdentityException(IdentityErrorCode::RoleUnknown, 'A role does not exist.', ['field' => 'roles']);
            }
        }
    }

    private static function notFound(): IdentityException
    {
        return new IdentityException(IdentityErrorCode::UserNotFound, 'The user does not exist.');
    }

    /** The user ID stored with a reset token; null for the operator, who has no user. */
    private static function issuer(Principal $actor): ?UserId
    {
        return $actor->isOperator() ? null : $actor->userId;
    }

    private static function encodeCursor(string $username): string
    {
        return rtrim(strtr(base64_encode($username), '+/', '-_'), '=');
    }

    /**
     * @throws IdentityException `identity.user.invalid_filter`
     */
    private static function decodeCursor(string $cursor): string
    {
        $decoded = preg_match('/\A[A-Za-z0-9_-]{1,100}\z/D', $cursor) === 1 ? base64_decode(strtr($cursor, '-_', '+/'), true) : false;
        if ($decoded === false || preg_match('/\A[a-z0-9._-]{3,64}\z/D', $decoded) !== 1) {
            throw new IdentityException(IdentityErrorCode::UserInvalidFilter, 'The page cursor is not valid.', ['field' => 'cursor']);
        }

        return $decoded;
    }
}
