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
 * `content:unpublish <id>`: makes a published item a draft again, as the operator (ADR-027 section 2). Like
 * {@see ContentPublishCommand}, it uses the current lock version.
 */
final class ContentUnpublishCommand extends ContentCommand
{
    public function name(): string
    {
        return 'content:unpublish';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition('content.cli.label.unpublish_summary', ContentModule::OWNER, [
            new ArgumentDefinition('id', 'content.cli.label.arg_id'),
        ]);
    }

    protected function execute(ContentUseCases $useCases, Input $input, Output $output): int
    {
        $id = self::id($input, 'id');
        $lock = $useCases->get->execute(self::operator(), $id)->item->lockVersion;
        $view = $useCases->unpublish->execute(self::operator(), $id, $lock);
        $output->message(ContentModule::OWNER, 'content.cli.info.unpublished', [
            'id' => $view->item->id->toString(),
            'state' => $view->item->state()->value,
            'lock' => $view->item->lockVersion,
        ]);

        return ExitCode::Success->value;
    }
}
