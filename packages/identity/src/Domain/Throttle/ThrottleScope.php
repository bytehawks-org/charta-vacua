<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Throttle;

/**
 * What a failure counter is keyed on (ADR-025 section 4). The limits live here, in one place.
 * `Mfa` is reserved for the MFA step of a later task.
 */
enum ThrottleScope: string
{
    case Account = 'account';
    case Address = 'address';
    case Reset = 'reset';
    case Mfa = 'mfa';

    /** Length of the counting window, in seconds (15 minutes). */
    public const int WINDOW_SECONDS = 900;

    /** Failures allowed in one window; the next attempt is throttled. */
    public function limit(): int
    {
        return match ($this) {
            self::Account, self::Mfa => 5,
            self::Address => 20,
            self::Reset => 10,
        };
    }
}
