<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Final handler of the pipeline: resolves the handler service of the matched
 * route from the container and calls it. A service that is missing (its module
 * was deactivated after routing was built) or is not a request handler is a
 * server fault: it gives `http.route.handler_invalid`, which the error
 * middleware maps to 500 without details.
 */
final class DispatchHandler implements RequestHandlerInterface
{
    public function __construct(private readonly ContainerInterface $container) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $route = $request->getAttribute(Route::class);
        if (!$route instanceof Route) {
            throw new \LogicException('DispatchHandler needs RoutingMiddleware before it.');
        }
        try {
            $service = $this->container->get($route->handlerServiceId);
        } catch (NotFoundExceptionInterface $e) {
            throw new HttpRouteException(HttpErrorCode::RouteHandlerInvalid, 'Handler service not found.', ['operationId' => $route->operationId], $e);
        }
        if (!$service instanceof RequestHandlerInterface) {
            throw new HttpRouteException(HttpErrorCode::RouteHandlerInvalid, 'Handler service is not a request handler.', ['operationId' => $route->operationId]);
        }

        return $service->handle($request);
    }
}
