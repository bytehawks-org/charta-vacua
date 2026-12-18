<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Presentation\Cli;

use ChartaVacua\Cli\ArgumentDefinition;
use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\ExitCode;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\OptionDefinition;
use ChartaVacua\Cli\Output;
use ChartaVacua\Content\Application\ContentUseCases;
use ChartaVacua\Content\ContentModule;

/**
 * `content:delete <id> --lock-version=N`: deletes an item and its revisions.
 * The lock version is required, like `If-Match` for the HTTP `DELETE`.
 */
final class ContentDeleteCommand extends ContentCommand
{
    public function name(): string
    {
        return 'content:delete';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition(
            'content.cli.label.delete_summary',
            ContentModule::OWNER,
            [new ArgumentDefinition('id', 'content.cli.label.arg_id')],
            [new OptionDefinition('lock-version', 'content.cli.label.opt_lock_version', true)],
        );
    }

    protected function execute(ContentUseCases $useCases, Input $input, Output $output): int
    {
        $id = self::id($input, 'id');
        $useCases->delete->execute(self::operator(), $id, self::lockVersion($input));
        $output->message(ContentModule::OWNER, 'content.cli.info.deleted', ['id' => $id->toString()]);

        return ExitCode::Success->value;
    }
}
