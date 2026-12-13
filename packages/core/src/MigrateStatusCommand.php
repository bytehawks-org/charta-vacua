<?php

declare(strict_types=1);

namespace ChartaVacua\Core;

use ChartaVacua\Cli\Command;
use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\ExitCode;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\Output;

/**
 * `migrate:status`: owner, version, name and state of every migration file,
 * tab-separated. It reads the journal and changes nothing. The exit code is 0
 * when the report could be produced, whatever the states are; errors
 * (unreachable database, invalid files) exit 1 with their code.
 */
final class MigrateStatusCommand implements Command
{
    public function __construct(private readonly MigrationService $migrations) {}

    public function name(): string
    {
        return 'migrate:status';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition('core.cli.label.migrate_status_summary');
    }

    public function run(Input $input, Output $output): int
    {
        $entries = $this->migrations->forMigration()->status();
        if ($entries === []) {
            $output->message(CoreModule::OWNER, 'core.cli.info.migrate_none_found');

            return ExitCode::Success->value;
        }
        $output->line(implode("\t", [
            $output->text(CoreModule::OWNER, 'core.cli.label.migrate_column_owner'),
            $output->text(CoreModule::OWNER, 'core.cli.label.migrate_column_version'),
            $output->text(CoreModule::OWNER, 'core.cli.label.migrate_column_name'),
            $output->text(CoreModule::OWNER, 'core.cli.label.migrate_column_state'),
        ]));
        foreach ($entries as $entry) {
            $output->line(implode("\t", [$entry->owner, sprintf('%04d', $entry->version), $entry->name, $entry->state->value]));
        }

        return ExitCode::Success->value;
    }
}
