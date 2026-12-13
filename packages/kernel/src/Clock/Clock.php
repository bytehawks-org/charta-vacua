<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Clock;

/**
 * Source of the current time. Tests inject a fixed clock.
 */
interface Clock
{
    /**
     * @return \DateTimeImmutable the current instant, always in the UTC time zone
     */
    public function now(): \DateTimeImmutable;
}
