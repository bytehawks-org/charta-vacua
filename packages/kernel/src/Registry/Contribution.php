<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Registry;

/**
 * One staged registry entry of a module.
 */
final readonly class Contribution
{
    public function __construct(
        public string $registry,
        public string $key,
        public mixed $value,
    ) {}
}
