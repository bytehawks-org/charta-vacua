<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Kernel\Clock\Clock;

/**
 * The "recent authentication" rule for token management (ADR-025 section 5).
 *
 * Passes only for a browser session principal whose `authenticated_at` (last password or MFA proof) is at most
 * {@see self::WINDOW_SECONDS} old and, when the user has MFA enabled, whose second factor is satisfied.
 * A bearer-authenticated principal never passes: a token cannot create or revoke tokens.
 */
final readonly class RecentAuthentication
{
    /** Ten minutes. */
    public const int WINDOW_SECONDS = 600;

    public function __construct(private Clock $clock, private MfaRequirement $mfa = new NoMfaRequirement()) {}

    /**
     * @throws IdentityException `identity.auth.reauthentication_required`
     */
    public function assert(Principal $principal): void
    {
        $age = $this->clock->now()->getTimestamp() - $principal->authenticatedAt->getTimestamp();
        $recent = $principal->isSession() && $age <= self::WINDOW_SECONDS;
        $mfaOk = !$this->mfa->isEnabledFor($principal->userId) || $principal->mfaSatisfied;
        if (!$recent || !$mfaOk) {
            throw new IdentityException(IdentityErrorCode::AuthReauthenticationRequired, 'Recent authentication is required.');
        }
    }
}
