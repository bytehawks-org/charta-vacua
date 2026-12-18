<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Http;

use ChartaVacua\Http\FieldError;
use ChartaVacua\Http\HttpProblem;
use ChartaVacua\Identity\Application\MfaService;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Auth\PrincipalAccessor;
use ChartaVacua\Identity\IdentityErrorCode;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * The operations of `/api/v1/auth/mfa` (ADR-025 section 6). Each method is one OpenAPI operation.
 *
 * The middleware authenticates the caller and checks CSRF. A session that waits for its second factor
 * reaches only {@see self::verify()}. The management calls need a browser session and the "recent
 * authentication" rule (checked by the use case: 403 `identity.auth.reauthentication_required`).
 *
 * The TOTP secret appears only in the response of {@see self::begin()}, and the recovery codes only in the
 * responses of {@see self::confirm()} and {@see self::regenerateRecoveryCodes()}. No code is echoed in any
 * error. Every response is `Cache-Control: no-store`.
 */
final class MfaApi
{
    public function __construct(
        private readonly MfaService $mfa,
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
    ) {}

    /** `POST /auth/mfa/totp` */
    public function begin(ServerRequestInterface $request): ResponseInterface
    {
        $principal = self::principal($request);
        $start = $this->guard(fn() => $this->mfa->beginEnrolment($principal), 422);

        return $this->json(200, ['secret' => $start->secret, 'otpauthUri' => $start->otpauthUri]);
    }

    /** `POST /auth/mfa/totp/confirm` */
    public function confirm(ServerRequestInterface $request): ResponseInterface
    {
        $principal = self::principal($request);
        $body = JsonBody::strings($request, ['code']);
        $codes = $this->guard(fn() => $this->mfa->confirm($principal, $body['code']), 422);

        return $this->json(200, ['recoveryCodes' => $codes]);
    }

    /** `DELETE /auth/mfa/totp` */
    public function disable(ServerRequestInterface $request): ResponseInterface
    {
        $principal = self::principal($request);
        [$code, $recovery] = self::factor($request);
        $this->guard(fn() => $this->mfa->disable($principal, $code, $recovery), 422);

        return $this->responses->createResponse(204)->withHeader('Cache-Control', 'no-store');
    }

    /** `POST /auth/mfa/recovery-codes` */
    public function regenerateRecoveryCodes(ServerRequestInterface $request): ResponseInterface
    {
        $principal = self::principal($request);
        [$code, $recovery] = self::factor($request);
        $codes = $this->guard(fn() => $this->mfa->regenerateRecoveryCodes($principal, $code, $recovery), 422);

        return $this->json(200, ['recoveryCodes' => $codes]);
    }

    /** `POST /auth/mfa` */
    public function verify(ServerRequestInterface $request): ResponseInterface
    {
        $principal = self::principal($request);
        [$code, $recovery] = self::factor($request);
        $issued = $this->guard(fn() => $this->mfa->completeLogin($principal, $code, $recovery), 401);

        return $this->json(200, [
            'user' => ['id' => $principal->userId->toString(), 'username' => $principal->username, 'displayName' => $principal->displayName],
            'csrfToken' => $issued->session->csrfText(),
            'mfaRequired' => false,
        ])->withHeader('Set-Cookie', SessionCookie::issue($issued->token()));
    }

    /**
     * @throws HttpProblem 401 without a principal; 403 for a token principal (these operations need a browser session)
     */
    private static function principal(ServerRequestInterface $request): Principal
    {
        $principal = PrincipalAccessor::fromRequest($request)
            ?? throw new HttpProblem(401, IdentityErrorCode::AuthRequired, 'Authentication is required.');
        if (!$principal->isSession()) {
            throw new HttpProblem(403, IdentityErrorCode::AuthSessionRequired, 'This operation needs a browser session.');
        }

        return $principal;
    }

    /**
     * Reads the second factor of a request body: exactly one of `code` (TOTP) and `recoveryCode`.
     *
     * @return array{?string, ?string} the TOTP code and the recovery code, one of them null
     *
     * @throws HttpProblem 415, 400, 422 (not an object, unknown member, wrong type, none or both given)
     */
    private static function factor(ServerRequestInterface $request): array
    {
        $body = JsonBody::fields($request, ['code', 'recoveryCode']);
        $errors = [];
        foreach (['code', 'recoveryCode'] as $field) {
            if (array_key_exists($field, $body) && !is_string($body[$field])) {
                $errors[] = new FieldError('/' . $field, 'input.type');
            }
        }
        if ($errors === [] && (array_key_exists('code', $body) === array_key_exists('recoveryCode', $body))) {
            $errors[] = new FieldError('/code', array_key_exists('code', $body) ? 'input.exclusive' : 'input.required');
        }
        if ($errors !== []) {
            throw new HttpProblem(422, IdentityErrorCode::ValidationFailed, 'The request body is not valid.', $errors);
        }
        $code = $body['code'] ?? null;
        $recovery = $body['recoveryCode'] ?? null;

        return [is_string($code) ? $code : null, is_string($recovery) ? $recovery : null];
    }

    /**
     * @template T
     *
     * @param \Closure(): T $call
     * @param int $invalidCodeStatus see {@see AuthProblems::from()}
     *
     * @return T
     */
    private function guard(\Closure $call, int $invalidCodeStatus): mixed
    {
        try {
            return $call();
        } catch (\Throwable $e) {
            throw AuthProblems::from($e, '/newPassword', $invalidCodeStatus) ?? $e;
        }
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
}
