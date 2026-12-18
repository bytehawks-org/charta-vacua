<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Cli;

use ChartaVacua\Cli\ArgumentDefinition;
use ChartaVacua\Cli\Command;
use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\ExitCode;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\Output;
use ChartaVacua\Identity\Application\MfaService;
use ChartaVacua\Identity\IdentityModule;

/**
 * `user:mfa:reset <username>`: operator recovery (ADR-025 sections 2 and 6). Deletes the TOTP secret and the recovery
 * codes of a user and ends the sessions of the user, so a user who lost the authenticator app, the recovery codes or
 * (after a change of `app.secret_key`) the readable secret can sign in with the password again and enrol anew.
 * Shell access is the trust boundary. The output holds no secret and no code.
 */
final class MfaResetCommand implements Command
{
    /**
     * @param \Closure(): MfaService $mfa
     */
    public function __construct(private readonly \Closure $mfa) {}

    public function name(): string
    {
        return 'user:mfa:reset';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition('identity.cli.label.mfa_reset_summary', IdentityModule::OWNER, [
            new ArgumentDefinition('username', 'identity.cli.label.arg_username'),
        ]);
    }

    public function run(Input $input, Output $output): int
    {
        $username = (string) $input->argument('username');
        $had = $this->mfa->__invoke()->reset($username);
        $output->message(IdentityModule::OWNER, $had ? 'identity.cli.info.mfa_reset' : 'identity.cli.info.mfa_reset_none', ['username' => $username]);

        return ExitCode::Success->value;
    }
}
