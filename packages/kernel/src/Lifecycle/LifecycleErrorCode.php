<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Lifecycle;

use ChartaVacua\Kernel\Error\ErrorCode;

/**
 * Lifecycle and fault isolation error codes (ADR-003, ADR-020 section 6).
 */
enum LifecycleErrorCode: string implements ErrorCode
{
    case InvalidTransition = 'kernel.lifecycle.invalid_transition';
    case UnknownComponent = 'kernel.lifecycle.unknown_component';
    case CoreImmutable = 'kernel.lifecycle.core_immutable';
    case CoreFailed = 'kernel.lifecycle.core_failed';
    case RegisterFailed = 'kernel.lifecycle.register_failed';
    case BootFailed = 'kernel.lifecycle.boot_failed';
    case FatalError = 'kernel.lifecycle.fatal_error';
    case StaleMarker = 'kernel.lifecycle.stale_marker';
    case DependencySuspended = 'kernel.lifecycle.dependency_suspended';

    public function owner(): string
    {
        return 'charta/core';
    }
}
