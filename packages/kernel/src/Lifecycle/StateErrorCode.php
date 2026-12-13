<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Lifecycle;

use ChartaVacua\Kernel\Error\ErrorCode;

/**
 * Error codes of the component state store and the boot markers.
 */
enum StateErrorCode: string implements ErrorCode
{
    case Corrupt = 'kernel.state.corrupt';
    case Unwritable = 'kernel.state.unwritable';
    case Conflict = 'kernel.state.conflict';

    public function owner(): string
    {
        return 'charta/core';
    }
}
