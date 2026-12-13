<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

/**
 * Node of the routing trie. Mutable only while {@see RouterBuilder} fills it;
 * the {@see Router} never writes to it.
 *
 * @internal
 */
final class RouteNode
{
    /** @var array<string, RouteNode> literal segment => child */
    public array $literals = [];
    /** Child for a `{param}` segment; the parameter name is read from the route. */
    public ?RouteNode $param = null;
    /** @var array<string, Route> method => route that ends here */
    public array $routes = [];
}
