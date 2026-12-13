<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Bootstrap;

use ChartaVacua\Kernel\Container\Container;
use ChartaVacua\Kernel\Registry\RegistrySet;

/**
 * Result of {@see Kernel::boot()}: a frozen container, frozen registries and the report.
 */
final readonly class BootedKernel
{
    public function __construct(
        private Container $container,
        private RegistrySet $registries,
        public BootReport $report,
    ) {}

    /**
     * For the composition root and entrypoint adapters only. Modules never
     * receive the container.
     */
    public function container(): Container
    {
        return $this->container;
    }

    public function registries(): RegistrySet
    {
        return $this->registries;
    }

    /**
     * Ends the request scope: drops request instances and resets singletons.
     */
    public function resetRequestScope(): void
    {
        $this->container->resetRequestScope();
    }
}
