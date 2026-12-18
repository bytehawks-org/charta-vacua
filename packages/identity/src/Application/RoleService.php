<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Identity\Audit\AuditActor;
use ChartaVacua\Identity\Audit\AuditRecorder;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Authz\AccessDenied;
use ChartaVacua\Identity\Authz\Authorizer;
use ChartaVacua\Identity\Authz\PermissionRegistry;
use ChartaVacua\Identity\Domain\Role\Role;
use ChartaVacua\Identity\Domain\User\Username;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Kernel\Clock\Clock;

/**
 * Role administration: assign and revoke roles, change the permissions of a role (ADR-026 section 2).
 *
 * Every method authorizes `identity.role.manage` first, in the application layer. The CLI calls it as the operator
 * principal. There is no method that deletes a role: built-in roles cannot be deleted, and custom roles are out of scope
 * for M2. Roles take effect on the next request: the authorizer reads them per request.
 */
final readonly class RoleService
{
    public const string PERMISSION = 'identity.role.manage';

    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepositoryFactory $repositories,
        private Authorizer $authorizer,
        private PermissionRegistry $registry,
        private Clock $clock,
        private AuditRecorder $audit,
    ) {}

    /**
     * @return list<RoleOverview> roles ordered by key
     *
     * @throws AccessDenied
     */
    public function list(Principal $actor): array
    {
        $this->authorize($actor);

        return $this->transactions->run(function (Connection $connection): array {
            $overviews = [];
            foreach ($this->repositories->create($connection)->roles->list() as $role) {
                $overviews[] = new RoleOverview($role, array_values(array_filter($role->permissions, fn(string $permission): bool => !$this->registry->isActive($permission))));
            }

            return $overviews;
        });
    }

    /**
     * Gives a role to a user. Idempotent.
     *
     * @return bool false when the user already held the role
     *
     * @throws AccessDenied
     * @throws IdentityException `identity.user.not_found`, `identity.role.not_found`
     */
    public function grant(Principal $actor, string $username, string $roleKey): bool
    {
        $this->authorize($actor);
        $name = Username::of($username);
        $now = $this->clock->now();

        return $this->transactions->run(function (Connection $connection) use ($name, $roleKey, $now, $actor): bool {
            $repositories = $this->repositories->create($connection);
            $user = $repositories->users->findByUsername($name) ?? throw new IdentityException(IdentityErrorCode::UserNotFound, 'The user does not exist.');
            $this->requireRole($repositories, $roleKey);

            $changed = $repositories->roles->grant($user->id, $roleKey, $now);
            if ($changed) {
                $this->audit->record($connection, AuditActor::fromPrincipal($actor), 'identity.role.grant', 'user', $user->id->toString(), details: ['role' => $roleKey]);
            }

            return $changed;
        });
    }

    /**
     * Takes a role from a user. Idempotent.
     *
     * @return bool false when the user did not hold the role
     *
     * @throws AccessDenied
     * @throws IdentityException `identity.user.not_found`, `identity.role.not_found`, `identity.role.last_admin`
     */
    public function revoke(Principal $actor, string $username, string $roleKey): bool
    {
        $this->authorize($actor);
        $name = Username::of($username);

        return $this->transactions->run(function (Connection $connection) use ($name, $roleKey, $actor): bool {
            $repositories = $this->repositories->create($connection);
            $user = $repositories->users->findByUsername($name) ?? throw new IdentityException(IdentityErrorCode::UserNotFound, 'The user does not exist.');
            $this->requireRole($repositories, $roleKey);

            if ($roleKey === Role::ADMIN) {
                LastAdminGuard::assertMayLoseAdmin($repositories, $user->id);
            }
            $changed = $repositories->roles->revoke($user->id, $roleKey);
            if ($changed) {
                $this->audit->record($connection, AuditActor::fromPrincipal($actor), 'identity.role.revoke', 'user', $user->id->toString(), details: ['role' => $roleKey]);
            }

            return $changed;
        });
    }

    /**
     * Adds a permission to a role. The permission must be declared by an active module: a role never lists a permission
     * that nothing declares, because it would stay inactive.
     *
     * @return bool false when the role already listed it
     *
     * @throws AccessDenied
     * @throws IdentityException `identity.role.not_found`, `identity.role.invalid_permission`
     */
    public function addPermission(Principal $actor, string $roleKey, string $permission): bool
    {
        $this->authorize($actor);
        if (!$this->registry->isActive($permission)) {
            throw new IdentityException(IdentityErrorCode::RoleInvalidPermission, 'The permission is not declared by an active module.');
        }

        return $this->transactions->run(function (Connection $connection) use ($roleKey, $permission, $actor): bool {
            $repositories = $this->repositories->create($connection);
            $this->requireRole($repositories, $roleKey);
            $changed = $repositories->roles->addPermission($roleKey, $permission);
            if ($changed) {
                $this->audit->record($connection, AuditActor::fromPrincipal($actor), 'identity.role.permission_add', 'role', $roleKey, details: ['permission' => $permission]);
            }

            return $changed;
        });
    }

    /**
     * Removes a permission from a role. An inactive permission can be removed too (clean-up).
     *
     * @return bool false when the role did not list it
     *
     * @throws AccessDenied
     * @throws IdentityException `identity.role.not_found`
     */
    public function removePermission(Principal $actor, string $roleKey, string $permission): bool
    {
        $this->authorize($actor);

        return $this->transactions->run(function (Connection $connection) use ($roleKey, $permission, $actor): bool {
            $repositories = $this->repositories->create($connection);
            $this->requireRole($repositories, $roleKey);
            $changed = $repositories->roles->removePermission($roleKey, $permission);
            if ($changed) {
                $this->audit->record($connection, AuditActor::fromPrincipal($actor), 'identity.role.permission_remove', 'role', $roleKey, details: ['permission' => $permission]);
            }

            return $changed;
        });
    }

    /**
     * Checks `identity.role.manage` and records a denial (outcome `denied`) in its own transaction before it rethrows.
     * It runs before any transaction of the use case, so the denial row is not rolled back.
     *
     * @throws AccessDenied
     */
    private function authorize(Principal $actor): void
    {
        try {
            $this->authorizer->authorize($actor, self::PERMISSION);
        } catch (AccessDenied $denied) {
            $this->audit->denied($actor, $denied);

            throw $denied;
        }
    }

    private function requireRole(IdentityRepositories $repositories, string $roleKey): Role
    {
        return (Role::isValidKey($roleKey) ? $repositories->roles->find($roleKey) : null)
            ?? throw new IdentityException(IdentityErrorCode::RoleNotFound, 'The role does not exist.');
    }
}
