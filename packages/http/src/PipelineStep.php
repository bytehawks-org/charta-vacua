<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The handler that a middleware sees as "next": position `$index` of a
 * {@see Pipeline}. Internal; created per request so the pipeline stays immutable.
 *
 * @internal
 */
final readonly class PipelineStep implements RequestHandlerInterface
{
    /**
     * @param list<MiddlewareInterface> $middleware
     */
    public function __construct(
        private array $middleware,
        private RequestHandlerInterface $final,
        private int $index,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $current = $this->middleware[$this->index] ?? null;
        if ($current === null) {
            return $this->final->handle($request);
        }

        return $current->process($request, new self($this->middleware, $this->final, $this->index + 1));
    }
}
