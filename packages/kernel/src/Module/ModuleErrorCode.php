<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Module;

use ChartaVacua\Kernel\Error\ErrorCode;

/**
 * Module-level error codes (resolution, service visibility, entrypoint).
 */
enum ModuleErrorCode: string implements ErrorCode
{
    case DuplicateCore = 'kernel.module.duplicate_core';
    case CoreUnresolvable = 'kernel.module.core_unresolvable';
    case ServiceNotVisible = 'kernel.module.service_not_visible';
    case InvalidEntrypoint = 'kernel.module.invalid_entrypoint';

    public function owner(): string
    {
        return 'charta/core';
    }
}
