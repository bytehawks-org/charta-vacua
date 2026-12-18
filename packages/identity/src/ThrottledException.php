<?php

declare(strict_types=1);

namespace ChartaVacua\Identity;

/**
 * A throttle limit is reached (ADR-025 section 4). The attempt was refused
 * before any password check. `$retryAfter` is the number of seconds until the window ends.
 */
final class ThrottledException extends IdentityException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct(IdentityErrorCode::AuthThrottled, 'Too many failed attempts.', ['retryAfter' => $retryAfter]);
    }
}
