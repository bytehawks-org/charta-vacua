<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Container;

use ChartaVacua\Kernel\Error\ErrorCode;

/**
 * Stable, language-independent container error codes.
 */
enum ContainerErrorCode: string implements ErrorCode
{
    case DuplicateService = 'kernel.container.duplicate_service';
    case InvalidServiceId = 'kernel.container.invalid_service_id';
    case NotFound = 'kernel.container.not_found';
    case CircularDependency = 'kernel.container.circular_dependency';
    case InvalidFactoryResult = 'kernel.container.invalid_factory_result';
    case FactoryFailed = 'kernel.container.factory_failed';

    public function owner(): string
    {
        return 'charta/core';
    }
}
