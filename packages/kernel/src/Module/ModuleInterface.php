<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Module;

/**
 * Contract of every module (ADR-020 section 3).
 */
interface ModuleInterface
{
    /**
     * Declares services and contributions into the staging buffer.
     * No I/O and no business operations. A Throwable discards the buffer.
     */
    public function register(ModuleRegistration $registration): void;

    /**
     * Starts the module after all registries are validated and frozen.
     */
    public function boot(ModuleContext $context): void;
}
