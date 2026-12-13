<?php

declare(strict_types=1);

namespace ChartaVacua\Core;

use ChartaVacua\Cli\Command;
use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\ExitCode;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\OptionDefinition;
use ChartaVacua\Cli\Output;
use ChartaVacua\Database\Migration\MigrationOptions;

/**
 * `migrate [--allow-destructive --backup-verified] [--retry-interrupted]`.
 *
 * Applies the pending core migrations (ADR-023 section 6). It never runs on a
 * web request: only the CLI registers it. A failure exits 1 with the stable
 * code of the {@see \ChartaVacua\Database\MigrationException}.
 */
final class MigrateCommand implements Command
{
    public function __construct(private readonly MigrationService $migrations) {}

    public function name(): string
    {
        return 'migrate';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition(
            'core.cli.label.migrate_summary',
            options: [
                new OptionDefinition('allow-destructive', 'core.cli.label.option_allow_destructive'),
                new OptionDefinition('backup-verified', 'core.cli.label.option_backup_verified'),
                new OptionDefinition('retry-interrupted', 'core.cli.label.option_retry_interrupted'),
            ],
        );
    }

    public function run(Input $input, Output $output): int
    {
        $applied = $this->migrations->forMigration()->migrate(new MigrationOptions(
            $input->has('allow-destructive'),
            $input->has('backup-verified'),
            $input->has('retry-interrupted'),
        ));
        if ($applied === []) {
            $output->message(CoreModule::OWNER, 'core.cli.info.migrate_none_pending');

            return ExitCode::Success->value;
        }
        foreach ($applied as $entry) {
            $output->message(CoreModule::OWNER, 'core.cli.info.migrate_applied', [
                'owner' => $entry->owner,
                'version' => sprintf('%04d', $entry->version),
                'name' => $entry->name,
            ]);
        }

        return ExitCode::Success->value;
    }
}
