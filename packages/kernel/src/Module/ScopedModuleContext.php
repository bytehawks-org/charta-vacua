<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Module;

use ChartaVacua\Kernel\Container\Container;

/**
 * {@see ModuleContext} with the visibility rule of ADR-020. Built by the kernel.
 */
final class ScopedModuleContext implements ModuleContext
{
    /** @var array<string, true> */
    private readonly array $visibleOwners;

    /**
     * @param array<string, string> $requires the manifest `requires` of the module
     */
    public function __construct(
        private readonly string $moduleId,
        array $requires,
        private readonly Container $container,
    ) {
        $this->visibleOwners = [$moduleId => true, DependencyResolver::KERNEL_ID => true] + array_fill_keys(array_keys($requires), true);
    }

    public function moduleId(): string
    {
        return $this->moduleId;
    }

    public function service(string $id): object
    {
        $owner = $this->container->ownerOf($id);
        if ($owner !== null && !isset($this->visibleOwners[$owner])) {
            throw new ModuleException(
                ModuleErrorCode::ServiceNotVisible,
                sprintf('Service "%s" is not visible to module "%s".', $id, $this->moduleId),
                ['service' => $id, 'module' => $this->moduleId],
            );
        }

        return $this->container->get($id);
    }
}
