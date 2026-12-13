<?php

declare(strict_types=1);

namespace ChartaVacua\Core;

use ChartaVacua\Cli\Command;
use ChartaVacua\Http\Router;
use ChartaVacua\I18n\Translator;
use ChartaVacua\Kernel\Bootstrap\BootedKernel;

/**
 * Result of a successful boot, kept by {@see Application} for its lifetime.
 */
final readonly class Runtime
{
    /**
     * @param list<Command> $moduleCommands commands from the `cli.commands` registry of active modules
     */
    public function __construct(
        public Settings $settings,
        public BootedKernel $kernel,
        public Translator $translator,
        public Router $router,
        public array $moduleCommands,
    ) {}
}
