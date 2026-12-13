<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Accepts an incoming `X-Request-Id` only if it matches `^[A-Za-z0-9-]{8,64}$`
 * (ADR-022); otherwise it generates 16 random bytes as hex. The ID is stored
 * as the request attribute {@see ATTRIBUTE} and echoed in the response.
 * Keeping the pattern strict stops log and header injection.
 */
final class CorrelationIdMiddleware implements MiddlewareInterface
{
    public const string HEADER = 'X-Request-Id';
    public const string ATTRIBUTE = 'charta.correlation_id';
    private const string PATTERN = '/\A[A-Za-z0-9-]{8,64}\z/D';

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $incoming = $request->getHeaderLine(self::HEADER);
        $id = preg_match(self::PATTERN, $incoming) === 1 ? $incoming : bin2hex(random_bytes(16));

        return $handler->handle($request->withAttribute(self::ATTRIBUTE, $id))->withHeader(self::HEADER, $id);
    }
}
