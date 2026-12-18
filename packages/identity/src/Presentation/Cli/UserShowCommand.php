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
 * `user:show <username>`: one `label<TAB>value` line per field. It shows
 * whether the user has a password, never the hash.
 */
final class UserShowCommand extends UserCommand
{
    public function name(): string
    {
        return 'user:show';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition('identity.cli.label.show_summary', IdentityModule::OWNER, [
            new ArgumentDefinition('username', 'identity.cli.label.arg_username'),
        ]);
    }

    protected function execute(IdentityUseCases $useCases, Input $input, Output $output): int
    {
        $user = $useCases->getUser->execute((string) $input->argument('username'));
        $rows = [
            'column_id' => $user->id->toString(),
            'column_username' => $user->username->value,
            'column_status' => $user->status->value,
            'column_email' => (string) $user->email,
            'column_display_name' => $user->displayName,
            'column_has_password' => $output->text(IdentityModule::OWNER, $user->hasPassword() ? 'identity.cli.label.yes' : 'identity.cli.label.no'),
            'column_password_changed' => $user->passwordChangedAt === null ? '' : self::time($user->passwordChangedAt),
            'column_created' => self::time($user->createdAt),
            'column_updated' => self::time($user->updatedAt),
            'column_last_login' => $user->lastLoginAt === null ? '' : self::time($user->lastLoginAt),
        ];
        foreach ($rows as $label => $value) {
            $output->line($output->text(IdentityModule::OWNER, 'identity.cli.label.' . $label) . "\t" . $value);
        }

        return ExitCode::Success->value;
    }
}
