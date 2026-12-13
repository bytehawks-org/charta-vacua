<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Module;

/**
 * What a module sees while it boots. It does not expose the container.
 */
interface ModuleContext
{
    public function moduleId(): string;

    /**
     * Resolves a service the module owns, a kernel service (owner `charta/core`)
     * or a service of a module listed in its `requires`.
     *
     * This is a guard against accidental coupling, not a security boundary:
     * in-process code is trusted (ADR-008).
     *
     * @throws ModuleException `kernel.module.service_not_visible` for any other service
     */
    public function service(string $id): object;
}
