<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Auth;

use ChartaVacua\Http\HttpProblem;
use ChartaVacua\Identity\Application\MfaEnrolmentPolicy;
use ChartaVacua\Http\OriginPolicy;
use ChartaVacua\Http\RequestContext;
use ChartaVacua\Http\RequestContextHolder;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\Presentation\Http\SessionCookie;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Protects `/api` and `/api/...` (ADR-025 sections 3, 4 and 8; replaces the exposure guard of M1).
 * THREAT-MODEL TM-08 to TM-14.
 *
 * It runs before routing, inside the error middleware. For an API path:
 *  1. A session cookie together with an `Authorization: Bearer` header is ambiguous: 400 `identity.auth.ambiguous_credentials`.
 *  2. The {@see Authenticator} gives a principal, nothing, or a failure. The principal goes to the request
 *     attribute {@see RequestContext} and to the request-scoped holder.
 *  3. An operation that is not in {@see PublicOperations::ANONYMOUS} needs a principal: 401 `identity.auth.required`,
 *     or 401 `identity.session.expired` after an expired session. The decision uses literal `METHOD path` strings and
 *     never the route table, so an unknown `/api/` path gives the same 401 as a protected one and the response does not
 *     reveal which routes exist. A path that is only an encoded spelling of `/api` (`/%61pi`) is not an API path, so
 *     it reaches routing and gets 404 like before.
 *  4. A principal whose session still waits for a second factor reaches only {@see PublicOperations::MFA_PENDING}: else 403 `identity.auth.mfa_required`.
 *  5. CSRF (decision recorded in ADR-025 section 4): a POST, PUT, PATCH or DELETE authenticated by the session cookie needs
 *     `X-CSRF-Token` equal to the session token (`hash_equals`) AND an `Origin` header that the {@see OriginPolicy} allows;
 *     a missing or wrong value gives 403 `identity.csrf.failed`. A public operation has no session to bind: for
 *     it the `Origin` header is checked only when it is present, and a missing `Origin` is allowed (non-browser clients, such as the CLI or curl).
 *
 *  4b. A user who holds a role of `identity.mfa.required_roles` and has no confirmed TOTP reaches only
 *     {@see PublicOperations::MFA_ENROLMENT} (and the anonymous operations): else 403 `identity.mfa.enrolment_required`.
 *
 * The constructor takes extra anonymous operations (literal `METHOD path`, matched exactly): the composition root passes the
 * documentation operations only when `http.api_docs.public` is true. A present valid credential is still authenticated.
 *
 * `Authorization: Bearer` is handled by the {@see TokenAuthenticator}; a token principal gets no CSRF check (it is not a cookie credential).
 */
final class AuthenticationMiddleware implements MiddlewareInterface
{
    public const string API_PREFIX = '/api';
    public const string CSRF_HEADER = 'X-CSRF-Token';

    private const array UNSAFE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function __construct(
        private readonly Authenticator $authenticator,
        private readonly OriginPolicy $origins,
        private readonly ?RequestContextHolder $holder = null,
        private readonly ?MfaEnrolmentPolicy $enrolment = null,
        /** @var list<string> extra anonymous operations, literal `METHOD path` (for example the API documentation when `http.api_docs.public` is on) */
        private readonly array $extraAnonymous = [],
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        if ($path !== self::API_PREFIX && !str_starts_with($path, self::API_PREFIX . '/')) {
            return $handler->handle($request);
        }
        $method = $request->getMethod();

        if (SessionCookie::read($request) !== null && self::hasBearer($request)) {
            throw new HttpProblem(400, IdentityErrorCode::AuthAmbiguousCredentials, 'Send either a session cookie or a bearer token, not both.');
        }

        $result = $this->authenticator->authenticate($request);
        $principal = $result->principal;
        $anonymousAllowed = PublicOperations::isAnonymous($method, $path) || in_array($method . ' ' . $path, $this->extraAnonymous, true);

        if ($principal === null) {
            if (!$anonymousAllowed) {
                throw new HttpProblem(401, $result->failure ?? IdentityErrorCode::AuthRequired, 'Authentication is required.');
            }
            $this->assertOriginIfPresent($request, $method);

            return $handler->handle($request);
        }

        $request = $this->withPrincipal($request, $principal);
        if (!$principal->mfaSatisfied && !PublicOperations::isAllowedWhileMfaPending($method, $path)) {
            throw new HttpProblem(403, IdentityErrorCode::AuthMfaRequired, 'A second factor is required.');
        }
        if ($this->enrolment?->isEnrolmentRequired($principal) === true && !PublicOperations::isAllowedWhileMfaEnrolmentRequired($method, $path)) {
            throw new HttpProblem(403, IdentityErrorCode::MfaEnrolmentRequired, 'A second factor must be enrolled first.');
        }
        if ($principal->isSession() && in_array($method, self::UNSAFE_METHODS, true)) {
            if ($anonymousAllowed) {
                // Public operation (login while a cookie is present): the cookie is not the proof, so the Origin rule of a public operation applies.
                $this->assertOriginIfPresent($request, $method);
            } else {
                $this->assertCsrf($request, $principal);
            }
        }

        return $handler->handle($request);
    }

    private function assertOriginIfPresent(ServerRequestInterface $request, string $method): void
    {
        if (in_array($method, self::UNSAFE_METHODS, true) && $this->origins->hasOrigin($request) && !$this->origins->isAllowed($request)) {
            throw new HttpProblem(403, IdentityErrorCode::CsrfFailed, 'The Origin header is not allowed.');
        }
    }

    private function assertCsrf(ServerRequestInterface $request, Principal $principal): void
    {
        $expected = $principal->csrfToken();
        $given = $request->getHeader(self::CSRF_HEADER);
        // Both checks always run, so the response time does not tell which one failed.
        $tokenOk = $expected !== null && count($given) === 1 && hash_equals($expected, $given[0]);
        $originOk = $this->origins->isAllowed($request);
        if (!$tokenOk || !$originOk) {
            throw new HttpProblem(403, IdentityErrorCode::CsrfFailed, 'The CSRF check failed.');
        }
    }

    private function withPrincipal(ServerRequestInterface $request, Principal $principal): ServerRequestInterface
    {
        $context = $request->getAttribute(RequestContext::class);
        if (!$context instanceof RequestContext) {
            throw new \LogicException('AuthenticationMiddleware must run after LocaleMiddleware.');
        }
        $context = new RequestContext($context->correlationId, $context->locale, $principal);
        $this->holder?->set($context);

        return $request->withAttribute(RequestContext::class, $context);
    }

    private static function hasBearer(ServerRequestInterface $request): bool
    {
        foreach ($request->getHeader('Authorization') as $value) {
            if (preg_match('/\ABearer\s/i', ltrim($value)) === 1) {
                return true;
            }
        }

        return false;
    }
}
