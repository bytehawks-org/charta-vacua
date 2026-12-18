<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Authz;

/**
 * Loads the authorization matrix (`matrix.php`) and compares it with a route table.
 */
final class AuthorizationMatrix
{
    private function __construct() {}

    /**
     * @return array{operations: array<string, string|array{permission: string, allowedRole: string, deniedRole: string, deniedStatus?: int}>, pending: list<string>}
     */
    public static function load(): array
    {
        /** @var array{operations: array<string, string|array{permission: string, allowedRole: string, deniedRole: string, deniedStatus?: int}>, pending: list<string>} $matrix */
        $matrix = require __DIR__ . '/matrix.php';

        return $matrix;
    }

    /**
     * @param list<string> $routes strings `METHOD path operationId owner` of {@see \ChartaVacua\Tests\Fixtures\OpenApi\RouteSurface::routes()}
     *
     * @return array<string, array{method: string, path: string}> operationId => method and path template
     */
    public static function routesByOperation(array $routes): array
    {
        $byOperation = [];
        foreach ($routes as $route) {
            [$method, $path, $operationId] = explode(' ', $route, 4);
            $byOperation[$operationId] = ['method' => $method, 'path' => $path];
        }

        return $byOperation;
    }

    /**
     * @param array{operations: array<string, mixed>, pending: list<string>} $matrix
     * @param list<string> $operationIds
     *
     * @return list<string> routes with no entry
     */
    public static function uncovered(array $matrix, array $operationIds): array
    {
        return array_values(array_diff($operationIds, array_keys($matrix['operations']), $matrix['pending']));
    }

    /**
     * @param array{operations: array<string, mixed>, pending: list<string>} $matrix
     * @param list<string> $operationIds
     *
     * @return list<string> entries with no route
     */
    public static function stale(array $matrix, array $operationIds): array
    {
        return array_values(array_diff([...array_keys($matrix['operations']), ...$matrix['pending']], $operationIds));
    }
}
