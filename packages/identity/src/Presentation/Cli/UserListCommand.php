<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Cli;

use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\ExitCode;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\Output;
use ChartaVacua\Identity\Application\IdentityUseCases;
use ChartaVacua\Identity\IdentityModule;

/**
 * `user:list`: users ordered by username, tab-separated (at most 1,000).
 * The output has no password data.
 */
final class UserListCommand extends UserCommand
{
    public function name(): string
    {
        return 'user:list';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition('identity.cli.label.list_summary', IdentityModule::OWNER);
    }

    protected function execute(IdentityUseCases $useCases, Input $input, Output $output): int
    {
        $users = $useCases->listUsers->execute();
        if ($users === []) {
            $output->message(IdentityModule::OWNER, 'identity.cli.info.none_found');

            return ExitCode::Success->value;
        }
        $output->line(implode("\t", array_map(
            static fn(string $key): string => $output->text(IdentityModule::OWNER, 'identity.cli.label.' . $key),
            ['column_id', 'column_username', 'column_status', 'column_email', 'column_display_name'],
        )));
        foreach ($users as $user) {
            // Tabs inside a value would shift the columns: the output layer removes control characters.
            $output->line(implode("\t", [$user->id->toString(), $user->username->value, $user->status->value, (string) $user->email, $user->displayName]));
        }

        return ExitCode::Success->value;
    }
}
