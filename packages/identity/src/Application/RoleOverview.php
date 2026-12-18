<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Identity\Domain\Role\Role;

/**
 * A role with the subset of its permissions that no active module declares (those are never granted).
 */
final readonly class RoleOverview
{
    /**
     * @param list<string> $inactivePermissions
     */
    public function __construct(
        public Role $role,
        public array $inactivePermissions,
    ) {}
}
