<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Cli;

use ChartaVacua\Cli\ArgumentDefinition;
use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\ExitCode;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\OptionDefinition;
use ChartaVacua\Cli\Output;
use ChartaVacua\Identity\Application\IdentityUseCases;
use ChartaVacua\Identity\IdentityModule;

/**
 * `user:create <username> [--email= --display-name=]`: creates an active user.
 * The initial password is one line of standard input. With no input, the user
 * gets no usable password and the command prints a one-time reset token instead.
 */
final class UserCreateCommand extends UserCommand
{
    public function name(): string
    {
        return 'user:create';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition('identity.cli.label.create_summary', IdentityModule::OWNER, [
            new ArgumentDefinition('username', 'identity.cli.label.arg_username'),
        ], [
            new OptionDefinition('email', 'identity.cli.label.opt_email', true),
            new OptionDefinition('display-name', 'identity.cli.label.opt_display_name', true),
        ]);
    }

    protected function execute(IdentityUseCases $useCases, Input $input, Output $output): int
    {
        $username = (string) $input->argument('username');
        if ($this->passwords->isInteractive()) {
            $output->errorMessage(IdentityModule::OWNER, 'identity.cli.label.prompt_new_password');
        }
        $password = $this->passwords->read();

        $user = $useCases->createUser->execute($username, $input->option('email'), $input->option('display-name'), $password);
        $output->message(IdentityModule::OWNER, 'identity.cli.info.created', ['username' => $user->username->value, 'id' => $user->id->toString()]);
        if ($password === null) {
            $output->message(IdentityModule::OWNER, 'identity.cli.info.no_password');
            self::printToken($output, $useCases->issueResetToken->execute($user->username->value));
        }

        return ExitCode::Success->value;
    }
}
