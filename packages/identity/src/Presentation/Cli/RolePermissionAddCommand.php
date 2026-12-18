<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Cli;

use ChartaVacua\Cli\ArgumentDefinition;
use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\ExitCode;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\Output;
use ChartaVacua\Identity\Application\RoleService;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\IdentityModule;

/**
 * `role:permission:add <role> <permission>`: adds a permission that an active module declares to a role.
 */
final class RolePermissionAddCommand extends RoleCommand
{
    public function name(): string
    {
        return 'role:permission:add';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition('identity.cli.label.role_permission_add_summary', IdentityModule::OWNER, [
            new ArgumentDefinition('role', 'identity.cli.label.arg_role'),
            new ArgumentDefinition('permission', 'identity.cli.label.arg_permission'),
        ]);
    }

    protected function execute(RoleService $roles, Principal $operator, Input $input, Output $output): int
    {
        $role = (string) $input->argument('role');
        $permission = (string) $input->argument('permission');
        $changed = $roles->addPermission($operator, $role, $permission);
        $output->message(IdentityModule::OWNER, $changed ? 'identity.cli.info.permission_added' : 'identity.cli.info.permission_already_listed', ['role' => $role, 'permission' => $permission]);

        return ExitCode::Success->value;
    }
}
