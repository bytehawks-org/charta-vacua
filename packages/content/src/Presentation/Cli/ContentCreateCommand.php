<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Presentation\Cli;

use ChartaVacua\Cli\ArgumentDefinition;
use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\ExitCode;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\Output;
use ChartaVacua\Content\Application\ContentUseCases;
use ChartaVacua\Content\ContentModule;

/**
 * `content:create <file.json>`: creates an item from a JSON file in the body
 * format of `POST /api/v1/contents`.
 */
final class ContentCreateCommand extends ContentCommand
{
    public function name(): string
    {
        return 'content:create';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition('content.cli.label.create_summary', ContentModule::OWNER, [
            new ArgumentDefinition('file', 'content.cli.label.arg_file'),
        ]);
    }

    protected function execute(ContentUseCases $useCases, Input $input, Output $output): int
    {
        $view = $useCases->create->execute(self::operator(), $useCases->parser->parseCreate(self::readJson($input, 'file')));
        $output->message(ContentModule::OWNER, 'content.cli.info.created', [
            'id' => $view->item->id->toString(),
            'revision' => $view->revision->number,
            'lock' => $view->item->lockVersion,
        ]);

        return ExitCode::Success->value;
    }
}
