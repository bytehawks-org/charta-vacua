<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Cli;

use ChartaVacua\Cli\ArgumentDefinition;
use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\ExitCode;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\Output;
use ChartaVacua\Identity\Application\IdentityUseCases;
use ChartaVacua\Identity\IdentityModule;

/**
 * `user:disable <username>`: disables the user and revokes the user's credentials.
 */
final class UserDisableCommand extends UserCommand
{
    public function name(): string
    {
        return 'user:disable';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition('identity.cli.label.disable_summary', IdentityModule::OWNER, [
            new ArgumentDefinition('username', 'identity.cli.label.arg_username'),
        ]);
    }

    protected function execute(IdentityUseCases $useCases, Input $input, Output $output): int
    {
        $username = (string) $input->argument('username');
        $useCases->disableUser->execute($username);
        $output->message(IdentityModule::OWNER, 'identity.cli.info.disabled', ['username' => $username]);

        return ExitCode::Success->value;
    }
}
