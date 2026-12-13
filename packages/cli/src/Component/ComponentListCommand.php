<?php

declare(strict_types=1);

namespace ChartaVacua\Cli\Component;

use ChartaVacua\Cli\CliErrorCode;
use ChartaVacua\Cli\Command;
use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\ExitCode;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\OptionDefinition;
use ChartaVacua\Cli\Output;
use ChartaVacua\Cli\UsageException;
use ChartaVacua\Kernel\Lifecycle\ComponentState;
use ChartaVacua\Kernel\Lifecycle\ComponentStateStore;
use ChartaVacua\Kernel\Module\Manifest;

/**
 * Recovery command `component:list`: ID, state and reason code of every known
 * component, read from the state store and the discovered manifests. It does
 * not boot modules, so it works when a module breaks the boot (K03).
 *
 * Core components show the state `core`. A manifest without a record shows `-`.
 * Output is tab-separated, one component per line.
 */
final class ComponentListCommand implements Command
{
    /**
     * @param list<Manifest> $manifests manifests found by discovery, from the composition root
     * @param list<string> $coreIds IDs of core modules
     */
    public function __construct(
        private readonly ComponentStateStore $store,
        private readonly array $manifests,
        private readonly array $coreIds,
    ) {}

    public function name(): string
    {
        return 'component:list';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition(
            'core.cli.label.component_list_summary',
            options: [new OptionDefinition('state', 'core.cli.label.option_state', takesValue: true)],
        );
    }

    public function run(Input $input, Output $output): int
    {
        $filter = null;
        $given = $input->option('state');
        if ($given !== null) {
            $filter = ComponentState::tryFrom($given);
            if ($filter === null) {
                throw new UsageException(CliErrorCode::InvalidOptionValue, ['name' => '--state']);
            }
        }

        $records = $this->store->all();
        $ids = array_unique([
            ...$this->coreIds,
            ...array_map(static fn(Manifest $m): string => $m->id->value, $this->manifests),
            ...array_keys($records),
        ]);
        sort($ids);

        $rows = [];
        foreach ($ids as $id) {
            $record = array_key_exists($id, $records) ? $records[$id] : null;
            $state = in_array($id, $this->coreIds, true) ? 'core' : ($record === null ? '-' : $record->state->value);
            if ($filter !== null && $state !== $filter->value) {
                continue;
            }
            $rows[] = [$id, $state, $record->reasonCode ?? '-'];
        }
        if ($rows === []) {
            $output->message('charta/core', 'core.cli.info.component_list_empty');

            return ExitCode::Success->value;
        }
        $output->line(implode("\t", [
            $output->text('charta/core', 'core.cli.label.component_list_id'),
            $output->text('charta/core', 'core.cli.label.component_list_state'),
            $output->text('charta/core', 'core.cli.label.component_list_reason'),
        ]));
        foreach ($rows as $row) {
            $output->line(implode("\t", $row));
        }

        return ExitCode::Success->value;
    }
}
