<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * PSR-15 dispatcher: runs the middleware in list order, then the final handler.
 *
 * Immutable and re-entrant: the position lives in a per-call link object, so
 * one pipeline serves many requests. M0 order (composition root, T005):
 * correlation ID, locale, error mapping, body limit, routing; the final
 * handler is the {@see DispatchHandler}. Slots for authentication, CSRF and
 * authorization are reserved after routing for M2.
 */
final readonly class Pipeline implements RequestHandlerInterface
{
    /**
     * @param list<MiddlewareInterface> $middleware outermost first
     */
    public function __construct(
        private array $middleware,
        private RequestHandlerInterface $final,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return (new PipelineStep($this->middleware, $this->final, 0))->handle($request);
    }
}
