<?php

declare(strict_types=1);

namespace ChartaVacua\Cli\Component;

use ChartaVacua\Cli\ArgumentDefinition;
use ChartaVacua\Cli\Command;
use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\ExitCode;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\Output;
use ChartaVacua\Kernel\Lifecycle\ComponentLifecycle;
use ChartaVacua\Kernel\Lifecycle\ComponentState;
use ChartaVacua\Kernel\Lifecycle\LifecycleErrorCode;
use ChartaVacua\Kernel\Lifecycle\LifecycleException;
use ChartaVacua\Kernel\Module\ModuleId;

/**
 * Recovery commands `component:install`, `component:enable` and
 * `component:disable`. They call {@see ComponentLifecycle}, so the transition
 * policy, the core refusal and the compare-and-set apply. A refusal or a
 * `kernel.state.conflict` propagates as an exception; the application prints
 * its code and exits with 1.
 *
 * Only the state changes in M0 (no migrations, no hooks). The command never
 * loads module code.
 */
final class ComponentTransitionCommand implements Command
{
    private function __construct(
        private readonly string $name,
        private readonly string $summaryKey,
        private readonly ComponentState $target,
        private readonly ComponentLifecycle $lifecycle,
    ) {}

    public static function install(ComponentLifecycle $lifecycle): self
    {
        return new self('component:install', 'core.cli.label.component_install_summary', ComponentState::Installed, $lifecycle);
    }

    public static function enable(ComponentLifecycle $lifecycle): self
    {
        return new self('component:enable', 'core.cli.label.component_enable_summary', ComponentState::Enabled, $lifecycle);
    }

    public static function disable(ComponentLifecycle $lifecycle): self
    {
        return new self('component:disable', 'core.cli.label.component_disable_summary', ComponentState::Disabled, $lifecycle);
    }

    public function name(): string
    {
        return $this->name;
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition(
            $this->summaryKey,
            arguments: [new ArgumentDefinition('id', 'core.cli.label.argument_component_id')],
        );
    }

    public function run(Input $input, Output $output): int
    {
        $id = (string) $input->argument('id');
        // An invalid ID can have no record: report it as unknown, never pass it on.
        if (ModuleId::tryFrom($id) === null) {
            throw new LifecycleException(LifecycleErrorCode::UnknownComponent, 'Invalid component ID.', ['component' => $id]);
        }
        $this->lifecycle->transition($id, $this->target);
        $output->message('charta/core', 'core.cli.info.component_changed', ['id' => $id, 'state' => $this->target->value]);

        return ExitCode::Success->value;
    }
}
