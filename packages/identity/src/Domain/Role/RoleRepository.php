<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Role;

use ChartaVacua\Identity\Domain\User\UserId;

/**
 * Persistence of roles, role permissions and user roles. Every method runs on the connection of the calling
 * transaction. There is no method that deletes a role: built-in roles cannot be deleted (ADR-026 section 2).
 */
interface RoleRepository
{
    /**
     * @return list<Role> ordered by key, with their permissions
     */
    public function list(): array;

    public function find(string $key): ?Role;

    /**
     * @return list<string> role keys of the user, sorted
     */
    public function rolesOf(UserId $userId): array;

    /**
     * Role keys of several users with one query. Every given user has an entry, empty when it holds no role.
     *
     * @param list<UserId> $userIds
     * @return array<string, list<string>> role keys sorted, indexed by the user ID string
     */
    public function rolesOfMany(array $userIds): array;

    /**
     * The union of the permissions of the roles of the user (before the intersection with the active registry).
     *
     * @return list<string> sorted, without duplicates
     */
    public function permissionsOf(UserId $userId): array;

    /**
     * Locks the active users that hold the role and returns them (sorted by ID). The locks last until the transaction
     * ends, so two concurrent changes that would remove the last holder serialize: the second one sees the result of the
     * first. Used by the last-administrator guard.
     *
     * @return list<UserId>
     */
    public function lockActiveHolders(string $roleKey): array;

    /** @return bool false when the user already holds the role */
    public function grant(UserId $userId, string $roleKey, \DateTimeImmutable $now): bool;

    /** @return bool false when the user did not hold the role */
    public function revoke(UserId $userId, string $roleKey): bool;

    /** @return bool false when the role already lists the permission */
    public function addPermission(string $roleKey, string $permission): bool;

    /** @return bool false when the role did not list the permission */
    public function removePermission(string $roleKey, string $permission): bool;
}
