<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

/**
 * Immutable segment-based router built by {@see RouterBuilder}.
 *
 * Matching rules:
 * - A literal segment wins over a parameter at the same position. If the
 *   literal branch ends without a route for the method, the matcher backtracks
 *   to the parameter branch (`/a/b/{x}` and `/a/{y}/c` both match `/a/b/c`;
 *   the first wins).
 * - Literals compare against the raw path; a parameter value is
 *   percent-decoded and must be non-empty valid UTF-8 without NUL, else the
 *   path does not match (404).
 * - `HEAD` falls back to the `GET` route when no `HEAD` route exists. The
 *   emitter, not the router, drops the body (see {@see Emitter}).
 * - A path that matches only with other methods gives MethodNotAllowed with the
 *   allowed methods (`HEAD` is listed when `GET` is).
 * - No match gives NotFound. A path longer than {@see MAX_PATH_BYTES} or with
 *   more than {@see Route::MAX_SEGMENTS} segments never matches.
 */
final class Router
{
    public const int MAX_PATH_BYTES = 2048;

    public function __construct(private readonly RouteNode $tree) {}

    public function match(string $method, string $path): RouteMatch
    {
        if ($path === '' || $path[0] !== '/' || strlen($path) > self::MAX_PATH_BYTES) {
            return RouteMatch::notFound();
        }
        $segments = $path === '/' ? [] : explode('/', substr($path, 1));
        if (count($segments) > Route::MAX_SEGMENTS) {
            return RouteMatch::notFound();
        }

        $fallback = null;
        foreach ($this->candidates($this->tree, $segments, 0, []) as [$node, $values]) {
            $routes = $node->routes;
            $route = $routes[$method] ?? ($method === 'HEAD' ? ($routes['GET'] ?? null) : null);
            if ($route !== null) {
                return RouteMatch::found($route, self::bind($route, $values));
            }
            $fallback ??= $routes;
        }
        if ($fallback === null) {
            return RouteMatch::notFound();
        }
        $allowed = array_keys($fallback);
        if (in_array('GET', $allowed, true) && !in_array('HEAD', $allowed, true)) {
            $allowed[] = 'HEAD';
        }
        sort($allowed);

        return RouteMatch::methodNotAllowed($allowed);
    }

    /**
     * Terminal nodes that match the segments, literal branches first.
     *
     * @param list<string> $segments
     * @param list<string> $values decoded parameter values collected so far, by position
     *
     * @return \Generator<int, array{RouteNode, list<string>}>
     */
    private function candidates(RouteNode $node, array $segments, int $index, array $values): \Generator
    {
        if ($index === count($segments)) {
            if ($node->routes !== []) {
                yield [$node, $values];
            }

            return;
        }
        $segment = $segments[$index];
        if (isset($node->literals[$segment])) {
            yield from $this->candidates($node->literals[$segment], $segments, $index + 1, $values);
        }
        $param = $node->param;
        if ($param !== null && $segment !== '') {
            $value = rawurldecode($segment);
            if (mb_check_encoding($value, 'UTF-8') && !str_contains($value, "\0")) {
                yield from $this->candidates($param, $segments, $index + 1, [...$values, $value]);
            }
        }
    }

    /**
     * Parameter names come from the route, not from the trie: two routes may
     * name the same position differently.
     *
     * @param list<string> $values
     *
     * @return array<string, string>
     */
    private static function bind(Route $route, array $values): array
    {
        $params = [];
        $i = 0;
        foreach ($route->segments as $segment) {
            if ($segment[0] === '{') {
                $params[substr($segment, 1, -1)] = $values[$i++];
            }
        }

        return $params;
    }
}
