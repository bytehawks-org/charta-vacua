<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Auth;

/**
 * The operations that need no authentication, and the ones that a session with an open second-factor step may use
 * (ADR-025 sections 3 and 4).
 *
 * They are literal `METHOD path` strings, matched against the raw request path before routing. A literal list (no prefix, no
 * route lookup) means that an unknown path and a known protected path look the same to an anonymous caller: both are 401.
 * Keep the list in step with `packages/identity/openapi/identity.json`; a test checks it.
 */
final class PublicOperations
{
    /** Operations that an anonymous caller may call. */
    public const array ANONYMOUS = [
        'POST /api/v1/auth/login',
        'GET /api/v1/auth/session',
        'POST /api/v1/auth/password-reset',
    ];

    /** Operations that a session in the `mfa_pending` state may call, besides the anonymous ones. */
    public const array MFA_PENDING = [
        'POST /api/v1/auth/mfa',
        'POST /api/v1/auth/logout',
    ];

    private function __construct() {}

    public static function isAnonymous(string $method, string $path): bool
    {
        return in_array($method . ' ' . $path, self::ANONYMOUS, true);
    }

    public static function isAllowedWhileMfaPending(string $method, string $path): bool
    {
        return in_array($method . ' ' . $path, [...self::ANONYMOUS, ...self::MFA_PENDING], true);
    }
}
