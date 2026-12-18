<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Presentation\Cli;

use ChartaVacua\Cli\CliErrorCode;
use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\ExitCode;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\OptionDefinition;
use ChartaVacua\Cli\Output;
use ChartaVacua\Cli\UsageException;
use ChartaVacua\Content\Application\ContentUseCases;
use ChartaVacua\Content\ContentModule;
use ChartaVacua\Content\Domain\Pagination\PageRequest;
use ChartaVacua\Database\Uuid;

/**
 * `content:list [--type= --locale= --group= --limit= --cursor=]`: one page of
 * items, tab-separated, ordered by ID. The next cursor, when there is one, is
 * printed on the last line.
 */
final class ContentListCommand extends ContentCommand
{
    public function name(): string
    {
        return 'content:list';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition('content.cli.label.list_summary', ContentModule::OWNER, [], [
            new OptionDefinition('type', 'content.cli.label.opt_type', true),
            new OptionDefinition('locale', 'content.cli.label.opt_locale', true),
            new OptionDefinition('group', 'content.cli.label.opt_group', true),
            new OptionDefinition('limit', 'content.cli.label.opt_limit', true),
            new OptionDefinition('cursor', 'content.cli.label.opt_cursor', true),
        ]);
    }

    protected function execute(ContentUseCases $useCases, Input $input, Output $output): int
    {
        $limit = $input->option('limit');
        if ($limit !== null && preg_match('/\A[0-9]{1,9}\z/D', $limit) !== 1) {
            throw new UsageException(CliErrorCode::InvalidOptionValue, ['name' => '--limit']);
        }
        $group = null;
        if ($input->option('group') !== null) {
            $group = Uuid::tryParse($input->option('group'))
                ?? throw new UsageException(CliErrorCode::InvalidOptionValue, ['name' => '--group']);
        }

        $page = $useCases->list->execute(
            self::operator(),
            PageRequest::of($limit === null ? null : (int) $limit, $input->option('cursor')),
            $input->option('type'),
            $input->option('locale'),
            $group,
        );
        if ($page->items === []) {
            $output->message(ContentModule::OWNER, 'content.cli.info.none_found');

            return ExitCode::Success->value;
        }
        $output->line(implode("\t", array_map(
            static fn(string $key): string => $output->text(ContentModule::OWNER, 'content.cli.label.' . $key),
            ['column_id', 'column_type', 'column_locale', 'column_slug', 'column_lock_version', 'column_group'],
        )));
        foreach ($page->items as $listed) {
            $item = $listed->item;
            $output->line(implode("\t", [$item->id->toString(), $item->type, $item->locale->value, $item->slug->value, (string) $item->lockVersion, $item->translationGroupId->toString()]));
        }
        if ($page->nextCursor !== null) {
            $output->message(ContentModule::OWNER, 'content.cli.info.next_cursor', ['cursor' => $page->nextCursor]);
        }

        return ExitCode::Success->value;
    }
}
