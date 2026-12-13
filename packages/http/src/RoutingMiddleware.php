<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Matches the request and stores the {@see Route} under `Route::class` and each
 * path parameter as a request attribute of the same name. Throws a 404
 * `http.not_found` or a 405 `http.method_not_allowed` (with `Allow`) problem.
 */
final class RoutingMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly Router $router) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $match = $this->router->match($request->getMethod(), $request->getUri()->getPath());
        if ($match->kind === MatchKind::MethodNotAllowed) {
            throw new HttpProblem(405, HttpErrorCode::MethodNotAllowed, 'Method not allowed.', headers: ['Allow' => implode(', ', $match->allowed)]);
        }
        if ($match->route === null) {
            throw new HttpProblem(404, HttpErrorCode::NotFound, 'No route matches the path.');
        }
        $request = $request->withAttribute(Route::class, $match->route);
        foreach ($match->params as $name => $value) {
            $request = $request->withAttribute($name, $value);
        }

        return $handler->handle($request);
    }
}
