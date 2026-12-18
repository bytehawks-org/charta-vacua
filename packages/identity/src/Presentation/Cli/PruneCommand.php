<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Cli;

use ChartaVacua\Cli\Command;
use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\ExitCode;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\Output;
use ChartaVacua\Identity\Application\PruneExpired;
use ChartaVacua\Identity\IdentityModule;

/**
 * `identity:prune`: deletes expired sessions, finished throttle windows and used or expired reset tokens
 * (ADR-025 section 3). Run it from a scheduler. It prints counts only.
 */
final class PruneCommand implements Command
{
    /**
     * @param \Closure(): PruneExpired $prune provider, so that listing the commands opens no connection
     */
    public function __construct(private readonly \Closure $prune) {}

    public function name(): string
    {
        return 'identity:prune';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition('identity.cli.label.prune_summary', IdentityModule::OWNER);
    }

    public function run(Input $input, Output $output): int
    {
        $result = ($this->prune)()->execute();
        $output->message(IdentityModule::OWNER, 'identity.cli.info.pruned', [
            'sessions' => $result->sessions,
            'throttles' => $result->throttles,
            'tokens' => $result->resetTokens,
        ]);

        return ExitCode::Success->value;
    }
}
