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
 * `user:role:grant <username> <role>`: gives a role to a user. Idempotent.
 */
final class UserRoleGrantCommand extends RoleCommand
{
    public function name(): string
    {
        return 'user:role:grant';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition('identity.cli.label.role_grant_summary', IdentityModule::OWNER, [
            new ArgumentDefinition('username', 'identity.cli.label.arg_username'),
            new ArgumentDefinition('role', 'identity.cli.label.arg_role'),
        ]);
    }

    protected function execute(RoleService $roles, Principal $operator, Input $input, Output $output): int
    {
        $username = (string) $input->argument('username');
        $role = (string) $input->argument('role');
        $changed = $roles->grant($operator, $username, $role);
        $output->message(IdentityModule::OWNER, $changed ? 'identity.cli.info.role_granted' : 'identity.cli.info.role_already_granted', ['username' => $username, 'role' => $role]);

        return ExitCode::Success->value;
    }
}
