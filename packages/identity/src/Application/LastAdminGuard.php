<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Identity\Domain\Role\Role;
use ChartaVacua\Identity\Domain\User\UserId;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;

/**
 * The last active administrator cannot lose the `admin` role or be disabled (ADR-026, ADR-025 section 2). A system
 * without an administrator can be recovered only with shell access, so the application refuses the change itself.
 *
 * Call {@see self::assertMayLoseAdmin()} inside the transaction of the change, BEFORE the change. The check locks the
 * rows of the active administrators, so two concurrent changes that together would remove the last two administrators
 * cannot both pass. The operator (CLI) is guarded too: this is a safety rule, not an authorization.
 */
final class LastAdminGuard
{
    private function __construct() {}

    /**
     * @throws IdentityException `identity.role.last_admin` when the user is the only active holder of `admin`
     */
    public static function assertMayLoseAdmin(IdentityRepositories $repositories, UserId $userId): void
    {
        $holders = $repositories->roles->lockActiveHolders(Role::ADMIN);
        if (count($holders) === 1 && $holders[0]->equals($userId)) {
            throw new IdentityException(IdentityErrorCode::RoleLastAdmin, 'The last active administrator cannot lose the role or be disabled.');
        }
    }
}
