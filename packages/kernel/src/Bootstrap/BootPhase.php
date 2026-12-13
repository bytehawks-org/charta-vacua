<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Bootstrap;

/**
 * Phase of a non-core component that a boot marker records.
 */
enum BootPhase: string
{
    case Register = 'register';
    case Boot = 'boot';
}
