<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Module;

/**
 * Kind of a component. Only `module` is accepted by manifest v1; the other
 * cases are reserved for M5 (ADR-008, ADR-020 section 4) and are rejected.
 */
enum ModuleKind: string
{
    case Module = 'module';
    case Plugin = 'plugin';
    case Theme = 'theme';
    case Custom = 'custom';
}
