<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Cross-origin resource sharing for the API (ADR-025 section 8).
 *
 * `http.cors.allowed_origins` lists exact origins; the default is empty, which
 * switches CORS off (the middleware adds nothing). For a request whose `Origin`
 * is in the list:
 *  - a preflight (`OPTIONS` with `Access-Control-Request-Method`) is answered here with 204,
 *    the allowed methods and headers and a short `Access-Control-Max-Age`;
 *  - any other response gets `Access-Control-Allow-Origin` (that origin, never `*`),
 *    `Access-Control-Allow-Credentials: true` and an exposed header list.
 * `Vary: Origin` is added whenever the request has an `Origin` header, so a cache never mixes
 * answers for different origins.
 *
 * It sits outside the error middleware, so problem responses carry the headers too and a
 * browser can read a 401. A request from an origin that is not listed passes through without
 * any CORS header: the browser blocks the read. The CORS check is not an authorization check.
 */
final class CorsMiddleware implements MiddlewareInterface
{
    public const string ALLOWED_METHODS = 'GET, HEAD, POST, PUT, PATCH, DELETE';
    public const string ALLOWED_HEADERS = 'Content-Type, X-CSRF-Token, If-Match, Authorization';
    public const string EXPOSED_HEADERS = 'ETag, Location, Retry-After';
    public const int MAX_AGE_SECONDS = 600;

    /** @var list<string> */
    private array $origins;

    /**
     * @param list<string> $allowedOrigins exact origins
     *
     * @throws \InvalidArgumentException for `*` or any entry that is not a valid origin
     */
    public function __construct(array $allowedOrigins, private readonly ResponseFactoryInterface $responses)
    {
        foreach ($allowedOrigins as $origin) {
            if (!OriginPolicy::isValidOrigin($origin)) {
                throw new \InvalidArgumentException('Invalid CORS origin.');
            }
        }
        $this->origins = $allowedOrigins;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $values = $request->getHeader('Origin');
        if ($values === []) {
            return $handler->handle($request);
        }
        $origin = count($values) === 1 ? $values[0] : '';
        $allowed = $origin !== '' && in_array($origin, $this->origins, true);

        if ($allowed && $request->getMethod() === 'OPTIONS' && $request->hasHeader('Access-Control-Request-Method')) {
            return $this->responses->createResponse(204)
                ->withHeader('Access-Control-Allow-Origin', $origin)
                ->withHeader('Access-Control-Allow-Credentials', 'true')
                ->withHeader('Access-Control-Allow-Methods', self::ALLOWED_METHODS)
                ->withHeader('Access-Control-Allow-Headers', self::ALLOWED_HEADERS)
                ->withHeader('Access-Control-Max-Age', (string) self::MAX_AGE_SECONDS)
                ->withHeader('Cache-Control', 'no-store')
                ->withHeader('Vary', 'Origin');
        }

        $response = $handler->handle($request)->withAddedHeader('Vary', 'Origin');
        if (!$allowed) {
            return $response;
        }

        return $response
            ->withHeader('Access-Control-Allow-Origin', $origin)
            ->withHeader('Access-Control-Allow-Credentials', 'true')
            ->withHeader('Access-Control-Expose-Headers', self::EXPOSED_HEADERS);
    }
}
