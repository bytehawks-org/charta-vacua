<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Presentation\Cli;

use ChartaVacua\Cli\ArgumentDefinition;
use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\ExitCode;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\Output;
use ChartaVacua\Content\Application\ContentUseCases;
use ChartaVacua\Content\Document\CanonicalJson;
use ChartaVacua\Content\Document\DocumentHasher;
use ChartaVacua\Content\ContentModule;

/**
 * `content:show <id>`: the item and its current revision, one `label<TAB>value`
 * line each, then the fields and the document as canonical JSON (RFC 8785).
 */
final class ContentShowCommand extends ContentCommand
{
    public function name(): string
    {
        return 'content:show';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition('content.cli.label.show_summary', ContentModule::OWNER, [
            new ArgumentDefinition('id', 'content.cli.label.arg_id'),
        ]);
    }

    protected function execute(ContentUseCases $useCases, Input $input, Output $output): int
    {
        $view = $useCases->get->execute(self::operator(), self::id($input, 'id'));
        $item = $view->item;
        $revision = $view->revision;
        $rows = [
            'column_id' => $item->id->toString(),
            'column_group' => $item->translationGroupId->toString(),
            'column_type' => $item->type,
            'column_locale' => $item->locale->value,
            'column_slug' => $item->slug->value,
            'column_lock_version' => (string) $item->lockVersion,
            'column_revision' => (string) $revision->number,
            'column_title' => $revision->title,
            'column_hash' => $revision->documentHash,
            'column_created' => self::time($item->createdAt),
            'column_updated' => self::time($item->updatedAt),
        ];
        foreach ($rows as $label => $value) {
            $output->line($output->text(ContentModule::OWNER, 'content.cli.label.' . $label) . "\t" . $value);
        }
        $output->line($output->text(ContentModule::OWNER, 'content.cli.label.column_fields') . "\t" . CanonicalJson::encode($revision->fields === [] ? new \stdClass() : $revision->fields));
        $output->line($output->text(ContentModule::OWNER, 'content.cli.label.column_document') . "\t" . DocumentHasher::canonicalize($revision->document));

        return ExitCode::Success->value;
    }
}
