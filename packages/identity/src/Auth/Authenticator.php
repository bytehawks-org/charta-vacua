<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Auth;

use Psr\Http\Message\ServerRequestInterface;

/**
 * The authentication contract of the identity module (ADR-025 section 1): turns the credentials of a request into a principal.
 *
 * An implementation never throws for a bad or missing credential: it returns an anonymous or a failed
 * result. It does not check CSRF or authorization; the middleware and later layers do.
 */
interface Authenticator
{
    public function authenticate(ServerRequestInterface $request): AuthenticationResult;
}
