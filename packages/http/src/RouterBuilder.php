<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

/**
 * Collects routes and rejects conflicts at registration time (ADR-022).
 *
 * Two routes conflict when they have the same method and the same shape
 * (parameter names ignored: `/a/{id}` equals `/a/{name}`), or the same
 * operation ID. {@see add()} throws and leaves the builder unchanged.
 */
final class RouterBuilder
{
    private RouteNode $root;
    /** @var array<string, true> */
    private array $operations = [];

    public function __construct()
    {
        $this->root = new RouteNode();
    }

    /**
     * @throws HttpRouteException with `http.route.duplicate` or `http.route.duplicate_operation`
     */
    public function add(Route $route): void
    {
        if (isset($this->operations[$route->operationId])) {
            throw new HttpRouteException(HttpErrorCode::RouteDuplicateOperation, 'Duplicate operation ID.', ['operationId' => $route->operationId]);
        }
        $node = $this->root;
        foreach ($route->segments as $segment) {
            $node = $segment[0] === '{'
                ? ($node->param ??= new RouteNode())
                : ($node->literals[$segment] ??= new RouteNode());
        }
        if (isset($node->routes[$route->method])) {
            // At most empty intermediate nodes were created; they match nothing.
            throw new HttpRouteException(
                HttpErrorCode::RouteDuplicate,
                'Duplicate method and path.',
                ['operationId' => $route->operationId, 'method' => $route->method, 'path' => $route->shape()],
            );
        }
        $node->routes[$route->method] = $route;
        $this->operations[$route->operationId] = true;
    }

    public function build(): Router
    {
        return new Router($this->root);
    }
}
