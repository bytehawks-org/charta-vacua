<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Presentation\Cli;

use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\ExitCode;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\Output;
use ChartaVacua\Content\Application\ContentUseCases;
use ChartaVacua\Content\ContentModule;

/**
 * `content:type:list`: ID, version and localized label of every content type,
 * tab-separated.
 */
final class ContentTypeListCommand extends ContentCommand
{
    public function name(): string
    {
        return 'content:type:list';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition('content.cli.label.type_list_summary', ContentModule::OWNER);
    }

    protected function execute(ContentUseCases $useCases, Input $input, Output $output): int
    {
        $types = $useCases->listTypes->execute(self::operator());
        if ($types === []) {
            $output->message(ContentModule::OWNER, 'content.cli.info.none_found');

            return ExitCode::Success->value;
        }
        $output->line(implode("\t", [
            $output->text(ContentModule::OWNER, 'content.cli.label.column_id'),
            $output->text(ContentModule::OWNER, 'content.cli.label.column_version'),
            $output->text(ContentModule::OWNER, 'content.cli.label.column_label'),
        ]));
        foreach ($types as $type) {
            $output->line(implode("\t", [$type->id, (string) $type->version, $output->text($type->owner, $type->label)]));
        }

        return ExitCode::Success->value;
    }
}
