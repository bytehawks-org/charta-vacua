<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Http;

use ChartaVacua\Database\Uuid;
use ChartaVacua\Http\ClientAddressResolver;
use ChartaVacua\Http\HttpProblem;
use ChartaVacua\Identity\Application\ChangePassword;
use ChartaVacua\Identity\Application\Login;
use ChartaVacua\Identity\Application\Logout;
use ChartaVacua\Identity\Application\MfaEnrolmentPolicy;
use ChartaVacua\Identity\Application\MfaRequirement;
use ChartaVacua\Identity\Application\RedeemPasswordResetToken;
use ChartaVacua\Identity\Application\ThrottleService;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Auth\PrincipalAccessor;
use ChartaVacua\Identity\Domain\Throttle\ThrottleScope;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Identity\ThrottledException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * The operations of `/api/v1/auth` (ADR-025 sections 3 and 4). Each method is one OpenAPI operation.
 *
 * Authentication, the CSRF check and the Origin check are done before routing by
 * {@see \ChartaVacua\Identity\Auth\AuthenticationMiddleware}; the methods that need a session read
 * the principal from the request and fail with 401 if it is missing (a defence in depth).
 *
 * Every response that carries authentication data has `Cache-Control: no-store`. Secrets in a response:
 * the session token only in `Set-Cookie`, the CSRF token only in the JSON body of login, session and password
 * change. Nothing is written to a log.
 */
final class AuthApi
{
    public function __construct(
        private readonly Login $login,
        private readonly ChangePassword $changePassword,
        private readonly RedeemPasswordResetToken $redeemReset,
        private readonly ThrottleService $throttle,
        private readonly ClientAddressResolver $addresses,
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
        private readonly MfaRequirement $mfa,
        private readonly Logout $logout,
        private readonly ?MfaEnrolmentPolicy $enrolment = null,
    ) {}

    /** `POST /auth/login` */
    public function login(ServerRequestInterface $request): ResponseInterface
    {
        $body = JsonBody::strings($request, ['username', 'password']);
        $current = PrincipalAccessor::fromRequest($request);
        $replaces = $current !== null && $current->isSession() ? Uuid::tryParse($current->credentialId) : null;
        $result = $this->guard(fn() => $this->login->execute($body['username'], $body['password'], $this->addresses->resolve($request), $replaces));

        return $this->json(200, [
            'user' => self::userView($result->user->id->toString(), $result->user->username->value, $result->user->displayName),
            'csrfToken' => $result->session->session->csrfText(),
            'mfaRequired' => $result->mfaRequired,
        ])->withHeader('Set-Cookie', SessionCookie::issue($result->session->token()));
    }

    /** `POST /auth/logout` */
    public function logout(ServerRequestInterface $request): ResponseInterface
    {
        $principal = $this->sessionPrincipal($request);
        $this->logout->execute($principal);

        return $this->noContent()->withHeader('Set-Cookie', SessionCookie::expire());
    }

    /** `POST /auth/logout-all` */
    public function logoutAll(ServerRequestInterface $request): ResponseInterface
    {
        $principal = $this->sessionPrincipal($request);
        $this->logout->executeAll($principal);

        return $this->noContent()->withHeader('Set-Cookie', SessionCookie::expire());
    }

    /** `GET /auth/session` */
    public function session(ServerRequestInterface $request): ResponseInterface
    {
        $principal = PrincipalAccessor::fromRequest($request);
        if ($principal === null) {
            return $this->json(200, ['authenticated' => false]);
        }

        return $this->json(200, [
            'authenticated' => true,
            'user' => self::userView($principal->userId->toString(), $principal->username, $principal->displayName),
            'csrfToken' => $principal->csrfToken(),
            'mfaRequired' => !$principal->mfaSatisfied,
            'mfaEnabled' => $this->mfa->isEnabledFor($principal->userId),
            'mfaEnrolmentRequired' => $this->enrolment?->isEnrolmentRequired($principal) === true,
        ]);
    }

    /** `POST /auth/password` */
    public function changePassword(ServerRequestInterface $request): ResponseInterface
    {
        $principal = $this->sessionPrincipal($request);
        $body = JsonBody::strings($request, ['currentPassword', 'newPassword']);
        $issued = $this->guard(fn() => $this->changePassword->execute($principal->userId, Uuid::parse($principal->credentialId), $body['currentPassword'], $body['newPassword']));

        return $this->json(200, ['csrfToken' => $issued->session->csrfText()])
            ->withHeader('Set-Cookie', SessionCookie::issue($issued->token()));
    }

    /** `POST /auth/password-reset` */
    public function passwordReset(ServerRequestInterface $request): ResponseInterface
    {
        $body = JsonBody::strings($request, ['token', 'newPassword']);
        $address = $this->addresses->resolve($request);
        $wait = $this->throttle->retryAfter(ThrottleScope::Reset, $address);
        if ($wait > 0) {
            throw AuthProblems::from(new ThrottledException($wait)) ?? new \LogicException('Unmapped throttle failure.');
        }
        try {
            $this->redeemReset->execute($body['token'], $body['newPassword']);
        } catch (IdentityException $e) {
            if ($e->identityCode === IdentityErrorCode::ResetInvalidToken) {
                $this->throttle->recordFailure(ThrottleScope::Reset, $address);
            }

            throw AuthProblems::from($e, '/newPassword') ?? $e;
        }

        return $this->noContent();
    }

    /**
     * @throws HttpProblem 401 when the request has no session principal (the middleware normally stops it earlier); 403 for a token principal
     */
    private function sessionPrincipal(ServerRequestInterface $request): Principal
    {
        $principal = PrincipalAccessor::fromRequest($request)
            ?? throw new HttpProblem(401, IdentityErrorCode::AuthRequired, 'Authentication is required.');
        if (!$principal->isSession()) {
            throw new HttpProblem(403, IdentityErrorCode::AuthSessionRequired, 'This operation needs a browser session.');
        }

        return $principal;
    }

    /**
     * Runs a use case and turns a client-side failure into an {@see HttpProblem}.
     *
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return T
     */
    private function guard(\Closure $call): mixed
    {
        try {
            return $call();
        } catch (\Throwable $e) {
            throw AuthProblems::from($e) ?? $e;
        }
    }

    /**
     * @return array{id: string, username: string, displayName: string}
     */
    private static function userView(string $id, string $username, string $displayName): array
    {
        return ['id' => $id, 'username' => $username, 'displayName' => $displayName];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(int $status, array $data): ResponseInterface
    {
        return $this->responses->createResponse($status)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store')
            ->withBody($this->streams->createStream(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
    }

    private function noContent(): ResponseInterface
    {
        return $this->responses->createResponse(204)->withHeader('Cache-Control', 'no-store');
    }
}
