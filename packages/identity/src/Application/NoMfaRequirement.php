<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Identity\Domain\User\UserId;

/**
 * {@see MfaRequirement} for callers without an MFA store: no user has it enabled.
 */
final class NoMfaRequirement implements MfaRequirement
{
    public function isEnabledFor(UserId $userId): bool
    {
        return false;
    }
}
