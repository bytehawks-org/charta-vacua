<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Clock;

/**
 * Clock backed by the system time.
 */
final class SystemClock implements Clock
{
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
