<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Http;

use ChartaVacua\Http\HttpErrorCode;
use ChartaVacua\Http\HttpRouteException;
use ChartaVacua\Http\MatchKind;
use ChartaVacua\Http\Route;
use ChartaVacua\Http\Router;
use ChartaVacua\Http\RouterBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Router::class)]
#[CoversClass(RouterBuilder::class)]
#[CoversClass(\ChartaVacua\Http\RouteMatch::class)]
final class RouterTest extends TestCase
{
    private static function route(string $method, string $path, string $op): Route
    {
        return new Route($method, $path, $op, 'charta/core', 'svc.' . $op);
    }

    /**
     * @param list<Route> $routes
     */
    private static function router(array $routes): Router
    {
        $builder = new RouterBuilder();
        foreach ($routes as $route) {
            $builder->add($route);
        }

        return $builder->build();
    }

    #[Test]
    public function matchesLiteralsRootAndParameters(): void
    {
        $router = self::router([
            self::route('GET', '/', 'root'),
            self::route('GET', '/healthz', 'health'),
            self::route('GET', '/api/v1/content/{id}', 'get'),
            self::route('PUT', '/api/v1/content/{id}/rev/{rev}', 'put'),
        ]);

        self::assertSame('root', $router->match('GET', '/')->route?->operationId);
        self::assertSame('health', $router->match('GET', '/healthz')->route?->operationId);
        $get = $router->match('GET', '/api/v1/content/42');
        self::assertSame('get', $get->route?->operationId);
        self::assertSame(['id' => '42'], $get->params);
        $put = $router->match('PUT', '/api/v1/content/a%20b/rev/7');
        self::assertSame(['id' => 'a b', 'rev' => '7'], $put->params);
    }

    #[Test]
    public function aLiteralWinsOverAParameterAtTheSamePosition(): void
    {
        $router = self::router([
            self::route('GET', '/content/{id}', 'by_id'),
            self::route('GET', '/content/latest', 'latest'),
        ]);

        self::assertSame('latest', $router->match('GET', '/content/latest')->route?->operationId);
        self::assertSame('by_id', $router->match('GET', '/content/other')->route?->operationId);
    }

    #[Test]
    public function backtracksToTheParameterBranchWhenTheLiteralBranchDoesNotMatch(): void
    {
        $router = self::router([
            self::route('GET', '/a/b/x', 'literal'),
            self::route('GET', '/a/{p}/c', 'param'),
        ]);

        self::assertSame('param', $router->match('GET', '/a/b/c')->route?->operationId);
    }

    #[Test]
    public function routesWithTheSameShapeButDifferentParameterNamesBindTheirOwnNames(): void
    {
        $router = self::router([
            self::route('GET', '/a/{id}/x', 'one'),
            self::route('GET', '/a/{name}/y', 'two'),
        ]);

        self::assertSame(['id' => 'v'], $router->match('GET', '/a/v/x')->params);
        self::assertSame(['name' => 'v'], $router->match('GET', '/a/v/y')->params);
    }

    #[Test]
    public function returnsNotFoundForUnknownOrMalformedPaths(): void
    {
        $router = self::router([self::route('GET', '/a/{id}', 'a')]);

        foreach (['/b', '/a', '/a/1/2', '/a/', '//a/1', '', 'a/1', '/a/%ff', '/a/%00', '/a/' . str_repeat('x', 3000)] as $path) {
            self::assertSame(MatchKind::NotFound, $router->match('GET', $path)->kind, $path);
        }
        self::assertSame(MatchKind::NotFound, $router->match('GET', '/' . implode('/', array_fill(0, 40, 'a')))->kind);
    }

    #[Test]
    public function returnsMethodNotAllowedWithTheAllowedMethods(): void
    {
        $router = self::router([
            self::route('GET', '/c/{id}', 'get'),
            self::route('DELETE', '/c/{id}', 'delete'),
            self::route('POST', '/p', 'post'),
        ]);

        $match = $router->match('PUT', '/c/1');
        self::assertSame(MatchKind::MethodNotAllowed, $match->kind);
        self::assertSame(['DELETE', 'GET', 'HEAD'], $match->allowed);
        self::assertSame(['POST'], $router->match('GET', '/p')->allowed);
    }

    #[Test]
    public function headFallsBackToGetUnlessAHeadRouteExists(): void
    {
        $router = self::router([
            self::route('GET', '/a', 'get_a'),
            self::route('GET', '/b', 'get_b'),
            self::route('HEAD', '/b', 'head_b'),
            self::route('POST', '/c', 'post_c'),
        ]);

        self::assertSame('get_a', $router->match('HEAD', '/a')->route?->operationId);
        self::assertSame('head_b', $router->match('HEAD', '/b')->route?->operationId);
        self::assertSame(MatchKind::MethodNotAllowed, $router->match('HEAD', '/c')->kind);
    }

    #[Test]
    public function rejectsADuplicateMethodAndShapeEvenWithOtherParameterNames(): void
    {
        $builder = new RouterBuilder();
        $builder->add(self::route('GET', '/a/{id}', 'one'));

        try {
            $builder->add(self::route('GET', '/a/{name}', 'two'));
            self::fail('Expected an exception.');
        } catch (HttpRouteException $e) {
            self::assertSame(HttpErrorCode::RouteDuplicate, $e->httpCode);
        }
        // The other method on the same shape is fine, and the first route still works.
        $builder->add(self::route('POST', '/a/{name}', 'three'));
        self::assertSame('one', $builder->build()->match('GET', '/a/1')->route?->operationId);
    }

    #[Test]
    public function rejectsADuplicateOperationId(): void
    {
        $builder = new RouterBuilder();
        $builder->add(self::route('GET', '/a', 'same'));

        try {
            $builder->add(self::route('GET', '/b', 'same'));
            self::fail('Expected an exception.');
        } catch (HttpRouteException $e) {
            self::assertSame(HttpErrorCode::RouteDuplicateOperation, $e->httpCode);
        }
        self::assertSame(MatchKind::NotFound, $builder->build()->match('GET', '/b')->kind);
    }
}
