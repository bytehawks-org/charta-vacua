<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Cli;

use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\ExitCode;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\Output;
use ChartaVacua\Identity\Application\RoleService;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\IdentityModule;

/**
 * `role:list`: one tab-separated row per role and permission (role, built-in, permission, status). The status is
 * `inactive` for a permission that no active module declares: it is never granted. A role without permissions has one row with an empty permission.
 */
final class RoleListCommand extends RoleCommand
{
    public function name(): string
    {
        return 'role:list';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition('identity.cli.label.role_list_summary', IdentityModule::OWNER);
    }

    protected function execute(RoleService $roles, Principal $operator, Input $input, Output $output): int
    {
        $text = static fn(string $key): string => $output->text(IdentityModule::OWNER, 'identity.cli.label.' . $key);
        $output->line(implode("\t", [$text('column_role'), $text('column_builtin'), $text('column_permission'), $text('column_status')]));
        foreach ($roles->list($operator) as $overview) {
            $builtin = $text($overview->role->builtin ? 'yes' : 'no');
            if ($overview->role->permissions === []) {
                $output->line(implode("\t", [$overview->role->key, $builtin, '', '']));
            }
            foreach ($overview->role->permissions as $permission) {
                $status = $text(in_array($permission, $overview->inactivePermissions, true) ? 'status_inactive' : 'status_active');
                $output->line(implode("\t", [$overview->role->key, $builtin, $permission, $status]));
            }
        }

        return ExitCode::Success->value;
    }
}
