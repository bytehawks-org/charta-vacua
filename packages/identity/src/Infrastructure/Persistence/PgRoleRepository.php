<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Infrastructure\Persistence;

use ChartaVacua\Database\Connection;
use ChartaVacua\Identity\Domain\Role\Role;
use ChartaVacua\Identity\Domain\Role\RoleRepository;
use ChartaVacua\Identity\Domain\User\UserId;

/**
 * PostgreSQL implementation of {@see RoleRepository} for `cv_identity_role`, `cv_identity_role_permission` and `cv_identity_user_role`.
 */
final class PgRoleRepository implements RoleRepository
{
    public function __construct(private readonly Connection $connection) {}

    public function list(): array
    {
        $roles = $this->connection->fetchAll('SELECT key, label_key, builtin FROM cv_identity_role ORDER BY key');
        $grouped = [];
        foreach ($this->connection->fetchAll('SELECT role_key, permission FROM cv_identity_role_permission ORDER BY role_key, permission') as $row) {
            $grouped[(string) $row['role_key']][] = (string) $row['permission'];
        }

        return array_map(
            static fn(array $row): Role => new Role((string) $row['key'], (string) $row['label_key'], (bool) $row['builtin'], $grouped[(string) $row['key']] ?? []),
            $roles,
        );
    }

    public function find(string $key): ?Role
    {
        $row = $this->connection->fetchOne('SELECT key, label_key, builtin FROM cv_identity_role WHERE key = :key', ['key' => $key]);
        if ($row === null) {
            return null;
        }
        $permissions = array_map(
            static fn(array $permission): string => (string) $permission['permission'],
            $this->connection->fetchAll('SELECT permission FROM cv_identity_role_permission WHERE role_key = :key ORDER BY permission', ['key' => $key]),
        );

        return new Role((string) $row['key'], (string) $row['label_key'], (bool) $row['builtin'], $permissions);
    }

    public function rolesOf(UserId $userId): array
    {
        return array_map(
            static fn(array $row): string => (string) $row['role_key'],
            $this->connection->fetchAll('SELECT role_key FROM cv_identity_user_role WHERE user_id = :user ORDER BY role_key', ['user' => $userId]),
        );
    }

    public function rolesOfMany(array $userIds): array
    {
        $roles = [];
        $params = [];
        foreach ($userIds as $i => $userId) {
            $roles[$userId->toString()] = [];
            $params['u' . $i] = $userId->toString();
        }
        if ($params === []) {
            return [];
        }
        // Placeholders are generated from the position only; the IDs are bound values.
        $in = implode(', ', array_map(static fn(string $name): string => 'CAST(:' . $name . ' AS uuid)', array_keys($params)));
        foreach ($this->connection->fetchAll('SELECT user_id, role_key FROM cv_identity_user_role WHERE user_id IN (' . $in . ') ORDER BY user_id, role_key', $params) as $row) {
            $roles[(string) $row['user_id']][] = (string) $row['role_key'];
        }

        return $roles;
    }

    public function permissionsOf(UserId $userId): array
    {
        return array_map(
            static fn(array $row): string => (string) $row['permission'],
            $this->connection->fetchAll(
                'SELECT DISTINCT rp.permission
                   FROM cv_identity_user_role ur
                   JOIN cv_identity_role_permission rp ON rp.role_key = ur.role_key
                  WHERE ur.user_id = :user
                  ORDER BY rp.permission',
                ['user' => $userId],
            ),
        );
    }

    public function lockActiveHolders(string $roleKey): array
    {
        $select = "SELECT u.id FROM cv_identity_user u
                    WHERE u.status = 'active' AND EXISTS (SELECT 1 FROM cv_identity_user_role ur WHERE ur.user_id = u.id AND ur.role_key = :role)
                    ORDER BY u.id";
        // Lock first, in ID order (no deadlock between two guards), then read again: after a wait the second statement sees
        // what the first transaction committed. A row lock with a sub-select would re-check the old version of the role rows.
        foreach ($this->connection->fetchAll($select, ['role' => $roleKey]) as $row) {
            $this->connection->fetchOne('SELECT id FROM cv_identity_user WHERE id = :id FOR UPDATE', ['id' => (string) $row['id']]);
        }
        $holders = [];
        foreach ($this->connection->fetchAll($select, ['role' => $roleKey]) as $row) {
            $holders[] = UserId::tryFromString((string) $row['id']) ?? throw new \UnexpectedValueException('Invalid user ID in the database.');
        }

        return $holders;
    }

    public function grant(UserId $userId, string $roleKey, \DateTimeImmutable $now): bool
    {
        return $this->connection->execute(
            'INSERT INTO cv_identity_user_role (user_id, role_key, granted_at) VALUES (:user, :role, CAST(:now AS timestamptz)) ON CONFLICT DO NOTHING',
            ['user' => $userId, 'role' => $roleKey, 'now' => Timestamp::toSql($now)],
        ) === 1;
    }

    public function revoke(UserId $userId, string $roleKey): bool
    {
        return $this->connection->execute('DELETE FROM cv_identity_user_role WHERE user_id = :user AND role_key = :role', ['user' => $userId, 'role' => $roleKey]) === 1;
    }

    public function addPermission(string $roleKey, string $permission): bool
    {
        return $this->connection->execute(
            'INSERT INTO cv_identity_role_permission (role_key, permission) VALUES (:role, :permission) ON CONFLICT DO NOTHING',
            ['role' => $roleKey, 'permission' => $permission],
        ) === 1;
    }

    public function removePermission(string $roleKey, string $permission): bool
    {
        return $this->connection->execute('DELETE FROM cv_identity_role_permission WHERE role_key = :role AND permission = :permission', ['role' => $roleKey, 'permission' => $permission]) === 1;
    }
}
