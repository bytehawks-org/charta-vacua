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
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityModule;
use ChartaVacua\Identity\PasswordPolicyException;

/**
 * `user:password:reset <username> [--set]`: prints a one-time reset token
 * (valid for one hour). With `--set`, it reads a new password from one line of
 * standard input and sets it at once, which revokes the user's credentials.
 */
final class UserPasswordResetCommand extends UserCommand
{
    public function name(): string
    {
        return 'user:password:reset';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition('identity.cli.label.password_reset_summary', IdentityModule::OWNER, [
            new ArgumentDefinition('username', 'identity.cli.label.arg_username'),
        ], [
            new OptionDefinition('set', 'identity.cli.label.opt_set'),
        ]);
    }

    protected function execute(IdentityUseCases $useCases, Input $input, Output $output): int
    {
        $username = (string) $input->argument('username');
        if (!$input->has('set')) {
            self::printToken($output, $useCases->issueResetToken->execute($username));

            return ExitCode::Success->value;
        }

        if ($this->passwords->isInteractive()) {
            $output->errorMessage(IdentityModule::OWNER, 'identity.cli.label.prompt_new_password');
        }
        // No input is an empty password: the policy rejects it as too short.
        $password = $this->passwords->read() ?? throw new PasswordPolicyException([IdentityErrorCode::PasswordTooShort]);
        $useCases->setPassword->execute($username, $password);
        $output->message(IdentityModule::OWNER, 'identity.cli.info.password_set', ['username' => $username]);

        return ExitCode::Success->value;
    }
}
