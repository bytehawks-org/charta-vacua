<?php

declare(strict_types=1);

namespace ChartaVacua\Core;

use ChartaVacua\Http\HttpErrorCode;
use ChartaVacua\Http\HttpProblem;
use ChartaVacua\Kernel\Lifecycle\ComponentStateStore;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * `GET /readyz`: ready when the kernel booted (the request got here), the
 * component state store is readable and the database is ready (reachable, no
 * core migration pending; see {@see ReadinessProbe}, by default {@see DatabaseReadiness}). Otherwise it throws a 503 problem
 * (`kernel.unavailable`) without details; the cause stays out of the response.
 */
final class ReadyzHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly ComponentStateStore $store,
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
        private readonly ReadinessProbe $readiness,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $this->store->all();
        } catch (\Throwable $e) {
            throw new HttpProblem(503, HttpErrorCode::Unavailable, 'State store is not readable.', previous: $e);
        }

        try {
            $this->readiness->assertReady();
        } catch (\Throwable $e) {
            throw new HttpProblem(503, HttpErrorCode::Unavailable, 'Database is not ready.', previous: $e);
        }

        return $this->responses->createResponse(200)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store')
            ->withBody($this->streams->createStream('{"status":"ready"}'));
    }
}
