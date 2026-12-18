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
 * `content:revise <id> <file.json> --lock-version=N`: saves a new revision from
 * a JSON file in the body format of `POST /api/v1/contents/{id}/revisions`.
 * The option is the CLI form of the `If-Match` header.
 */
final class ContentReviseCommand extends ContentCommand
{
    public function name(): string
    {
        return 'content:revise';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition(
            'content.cli.label.revise_summary',
            ContentModule::OWNER,
            [new ArgumentDefinition('id', 'content.cli.label.arg_id'), new ArgumentDefinition('file', 'content.cli.label.arg_file')],
            [new OptionDefinition('lock-version', 'content.cli.label.opt_lock_version', true)],
        );
    }

    protected function execute(ContentUseCases $useCases, Input $input, Output $output): int
    {
        $id = self::id($input, 'id');
        $lock = self::lockVersion($input);
        $view = $useCases->revise->execute(self::operator(), $id, $lock, $useCases->parser->parseRevision(self::readJson($input, 'file')));
        $output->message(ContentModule::OWNER, 'content.cli.info.revised', [
            'id' => $view->item->id->toString(),
            'revision' => $view->revision->number,
            'lock' => $view->item->lockVersion,
        ]);

        return ExitCode::Success->value;
    }
}
