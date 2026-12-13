<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Lifecycle;

/**
 * Persisted lifecycle state of a non-core component (ADR-003).
 *
 * Only {@see self::Enabled} contributes at runtime.
 */
enum ComponentState: string
{
    case Discovered = 'discovered';
    case Rejected = 'rejected';
    case Validated = 'validated';
    case Installed = 'installed';
    case Enabled = 'enabled';
    case Disabled = 'disabled';
    case Incompatible = 'incompatible';
    case Failed = 'failed';
    case Uninstalled = 'uninstalled';
}
