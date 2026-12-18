<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Auth;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Asks several authenticators in order; the first one that does not answer "anonymous" decides (principal or failure).
 * The middleware refuses a request that carries both a session cookie and a bearer header before this runs.
 */
final readonly class ChainAuthenticator implements Authenticator
{
    /**
     * @param list<Authenticator> $authenticators
     */
    public function __construct(private array $authenticators) {}

    public function authenticate(ServerRequestInterface $request): AuthenticationResult
    {
        foreach ($this->authenticators as $authenticator) {
            $result = $authenticator->authenticate($request);
            if ($result->principal !== null || $result->failure !== null) {
                return $result;
            }
        }

        return AuthenticationResult::anonymous();
    }
}
