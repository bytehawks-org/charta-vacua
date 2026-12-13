<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

/**
 * Result of {@see Router::match()}.
 */
final readonly class RouteMatch
{
    /**
     * @param array<string, string> $params decoded path parameters (kind Found)
     * @param list<string> $allowed allowed methods, sorted (kind MethodNotAllowed)
     */
    private function __construct(
        public MatchKind $kind,
        public ?Route $route = null,
        public array $params = [],
        public array $allowed = [],
    ) {}

    /**
     * @param array<string, string> $params
     */
    public static function found(Route $route, array $params): self
    {
        return new self(MatchKind::Found, $route, $params);
    }

    public static function notFound(): self
    {
        return new self(MatchKind::NotFound);
    }

    /**
     * @param list<string> $allowed
     */
    public static function methodNotAllowed(array $allowed): self
    {
        return new self(MatchKind::MethodNotAllowed, allowed: $allowed);
    }
}
