<?php

declare(strict_types=1);

namespace ChartaVacua\Core;

use ChartaVacua\I18n\CatalogSource;

/**
 * Fixed owner => directory map, for paths that do not boot the kernel
 * (recovery CLI, configuration errors) and so have no registry.
 */
final readonly class ArrayCatalogSource implements CatalogSource
{
    /**
     * @param array<string, string> $directories
     */
    public function __construct(private array $directories) {}

    public function catalogDirectories(): array
    {
        return $this->directories;
    }
}
