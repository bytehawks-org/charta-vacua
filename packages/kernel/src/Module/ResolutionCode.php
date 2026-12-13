<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Module;

use ChartaVacua\Kernel\Error\ErrorCode;

/**
 * Why a module was excluded from the load order.
 */
enum ResolutionCode: string implements ErrorCode
{
    case DuplicateId = 'kernel.module.duplicate_id';
    case DependencyCycle = 'kernel.module.dependency_cycle';
    case MissingDependency = 'kernel.module.missing_dependency';
    case DependencyUnavailable = 'kernel.module.dependency_unavailable';
    case Incompatible = 'kernel.module.incompatible';
    case CoreDependsOnNonCore = 'kernel.module.core_depends_on_non_core';
    case DependencyExcluded = 'kernel.module.dependency_excluded';

    public function owner(): string
    {
        return 'charta/core';
    }
}
