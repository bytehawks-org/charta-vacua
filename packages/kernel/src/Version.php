<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel;

/**
 * Framework version string.
 *
 * Extensions use this value for compatibility checks. The value follows
 * Semantic Versioning, with a "-dev" suffix while the milestone is in progress.
 */
final class Version
{
    public const string VALUE = '0.1.0-dev';

    private function __construct() {}
}
