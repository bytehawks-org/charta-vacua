<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Configuration;

/**
 * Value type of a configuration option. Parsing is strict: no type coercion.
 */
enum ConfigType
{
    case String;
    case Int;
    case Bool;
    case StringList;
    /** A string restricted to {@see ConfigOption::$allowedValues}. */
    case Enum;
}
