<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Authz;

use ChartaVacua\Identity\Domain\User\UserId;

/**
 * Where the {@see RbacAuthorizer} reads the permissions that the roles of a user list.
 */
interface PermissionGrants
{
    /**
     * The union of the permissions of the roles of the user, as stored: it may name permissions that no active module declares.
     *
     * @return list<string>
     */
    public function permissionsOf(UserId $userId): array;
}
