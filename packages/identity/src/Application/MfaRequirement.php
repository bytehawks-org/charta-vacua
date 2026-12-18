<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Identity\Domain\User\UserId;

/**
 * Tells whether a user has multi-factor authentication enabled (ADR-025 sections 5 and 6).
 *
 * {@see TotpMfaRequirement} is the real implementation; {@see NoMfaRequirement} (always false) is for code and tests that have no MFA store.
 */
interface MfaRequirement
{
    public function isEnabledFor(UserId $userId): bool;
}
