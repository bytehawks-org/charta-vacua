<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Configuration;

/**
 * Where the effective value of a key comes from. Precedence, lowest first:
 * schema default, installation JSON file, environment variable.
 */
enum ConfigSource: string
{
    case Default = 'default';
    case File = 'file';
    case Environment = 'environment';
}
