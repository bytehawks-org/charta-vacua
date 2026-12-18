<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The handler service of one route: it calls one method of {@see AuthApi}.
 */
final class ApiOperation implements RequestHandlerInterface
{
    /**
     * @param \Closure(ServerRequestInterface): ResponseInterface $operation
     */
    public function __construct(private readonly \Closure $operation) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return ($this->operation)($request);
    }
}
