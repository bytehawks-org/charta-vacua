<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Session;

/**
 * State of a session (ADR-025 section 3). `MfaPending` is a session that
 * proved the password but not yet the second factor: it reaches only the MFA
 * step, the session query and logout.
 */
enum SessionState: string
{
    case Active = 'active';
    case MfaPending = 'mfa_pending';
}
