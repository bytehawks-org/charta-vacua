<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Exposure guard of the API (ADR-024 section 6, THREAT-MODEL TM-08/TM-25).
 *
 * Until authentication exists (M2), every request whose path is `/api` or
 * starts with `/api/` answers 403 `http.api_disabled`, unless the setting
 * `http.api.unauthenticated_local` is true. The check runs before routing, so
 * a disabled API does not reveal which paths exist (an unknown `/api/` path
 * gives the same 403). `/healthz`, `/readyz` and any other path are not affected.
 *
 * It must sit inside the error middleware, which renders the problem.
 */
final class ApiGuardMiddleware implements MiddlewareInterface
{
    public const string PREFIX = '/api';

    public function __construct(private readonly bool $unauthenticatedLocal) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$this->unauthenticatedLocal && self::isApiPath($request->getUri()->getPath())) {
            throw new HttpProblem(403, HttpErrorCode::ApiDisabled, 'The API is disabled.');
        }

        return $handler->handle($request);
    }

    private static function isApiPath(string $path): bool
    {
        return $path === self::PREFIX || str_starts_with($path, self::PREFIX . '/');
    }
}
