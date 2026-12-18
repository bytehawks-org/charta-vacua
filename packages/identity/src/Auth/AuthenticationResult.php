<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Auth;

use ChartaVacua\Identity\IdentityErrorCode;

/**
 * Outcome of {@see Authenticator::authenticate()}: a principal, no credentials at all (anonymous), or a
 * failure code (for example an expired session). An anonymous request is not an error: the middleware decides.
 */
final readonly class AuthenticationResult
{
    private function __construct(public ?Principal $principal, public ?IdentityErrorCode $failure) {}

    public static function authenticated(Principal $principal): self
    {
        return new self($principal, null);
    }

    public static function anonymous(): self
    {
        return new self(null, null);
    }

    public static function failed(IdentityErrorCode $code): self
    {
        return new self(null, $code);
    }
}
