<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Registry;

use ChartaVacua\Kernel\Error\ErrorCode;

/**
 * Registry error codes.
 */
enum RegistryErrorCode: string implements ErrorCode
{
    case Collision = 'kernel.registry.collision';
    case Unknown = 'kernel.registry.unknown';
    case InvalidKey = 'kernel.registry.invalid_key';
    case InvalidName = 'kernel.registry.invalid_name';
    case Frozen = 'kernel.registry.frozen';
    case AlreadyDefined = 'kernel.registry.already_defined';

    public function owner(): string
    {
        return 'charta/core';
    }
}
