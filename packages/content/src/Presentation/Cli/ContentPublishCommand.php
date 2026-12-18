<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Presentation\Cli;

use ChartaVacua\Cli\ArgumentDefinition;
use ChartaVacua\Cli\CliErrorCode;
use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\ExitCode;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\OptionDefinition;
use ChartaVacua\Cli\Output;
use ChartaVacua\Cli\UsageException;
use ChartaVacua\Content\Application\ContentUseCases;
use ChartaVacua\Content\ContentModule;

/**
 * `content:publish <id> [--revision=n]`: publishes the current revision, or revision n, as the operator (ADR-027 section 2).
 *
 * The operator needs no `If-Match`: the command reads the current lock version and uses it. A change between the read and
 * the publish fails with `content.item.stale`, like for the API.
 */
final class ContentPublishCommand extends ContentCommand
{
    public function name(): string
    {
        return 'content:publish';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition(
            'content.cli.label.publish_summary',
            ContentModule::OWNER,
            [new ArgumentDefinition('id', 'content.cli.label.arg_id')],
            [new OptionDefinition('revision', 'content.cli.label.opt_revision', true)],
        );
    }

    protected function execute(ContentUseCases $useCases, Input $input, Output $output): int
    {
        $id = self::id($input, 'id');
        $text = $input->option('revision');
        if ($text !== null && preg_match('/\A[1-9][0-9]{0,8}\z/D', $text) !== 1) {
            throw new UsageException(CliErrorCode::InvalidOptionValue, ['name' => '--revision']);
        }
        $lock = $useCases->get->execute(self::operator(), $id)->item->lockVersion;
        $view = $useCases->publish->execute(self::operator(), $id, $lock, $text === null ? null : (int) $text);
        $output->message(ContentModule::OWNER, 'content.cli.info.published', [
            'id' => $view->item->id->toString(),
            'state' => $view->item->state()->value,
            'lock' => $view->item->lockVersion,
        ]);

        return ExitCode::Success->value;
    }
}
