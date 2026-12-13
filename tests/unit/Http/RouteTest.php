<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Http;

use ChartaVacua\Http\HttpErrorCode;
use ChartaVacua\Http\HttpRouteException;
use ChartaVacua\Http\Route;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Route::class)]
#[CoversClass(HttpRouteException::class)]
final class RouteTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function validTemplates(): iterable
    {
        yield 'root' => ['/'];
        yield 'literal' => ['/healthz'];
        yield 'nested' => ['/api/v1/content'];
        yield 'param' => ['/api/v1/content/{id}'];
        yield 'two params' => ['/a/{x}/b/{y_2}'];
        yield 'dots and tilde' => ['/files/a.b~c-d_e'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidTemplates(): iterable
    {
        yield 'empty' => [''];
        yield 'no leading slash' => ['a/b'];
        yield 'trailing slash' => ['/a/'];
        yield 'double slash' => ['/a//b'];
        yield 'duplicate param' => ['/a/{id}/b/{id}'];
        yield 'bad param name' => ['/a/{1id}'];
        yield 'empty param' => ['/a/{}'];
        yield 'mixed segment' => ['/a/x{id}'];
        yield 'regex' => ['/a/(\d+)'];
        yield 'wildcard' => ['/a/*'];
        yield 'query' => ['/a?x=1'];
        yield 'space' => ['/a b'];
        yield 'non ascii' => ['/caffè'];
        yield 'too many segments' => ['/' . implode('/', array_fill(0, 33, 'a'))];
    }

    #[Test]
    #[DataProvider('validTemplates')]
    public function acceptsValidTemplates(string $template): void
    {
        $route = new Route('GET', $template, 'op', 'charta/core', 'svc');

        self::assertSame($template, $template === '/' ? '/' : '/' . implode('/', $route->segments));
    }

    #[Test]
    #[DataProvider('invalidTemplates')]
    public function rejectsInvalidTemplates(string $template): void
    {
        try {
            new Route('GET', $template, 'op', 'charta/core', 'svc');
            self::fail('Expected an exception.');
        } catch (HttpRouteException $e) {
            self::assertSame(HttpErrorCode::RouteInvalidTemplate, $e->httpCode);
        }
    }

    #[Test]
    public function rejectsInvalidMethodOperationOwnerAndHandler(): void
    {
        foreach ([
            ['TRACE', 'op', 'o', 's'],
            ['get', 'op', 'o', 's'],
            ['GET', '1op', 'o', 's'],
            ['GET', 'op id', 'o', 's'],
            ['GET', 'op', '', 's'],
            ['GET', 'op', 'o', ''],
        ] as [$method, $op, $owner, $service]) {
            try {
                new Route($method, '/a', $op, $owner, $service);
                self::fail('Expected an exception for ' . $method . ' ' . $op);
            } catch (HttpRouteException $e) {
                self::assertSame(HttpErrorCode::RouteInvalid, $e->httpCode);
            }
        }
    }

    #[Test]
    public function theShapeIgnoresParameterNames(): void
    {
        $a = new Route('GET', '/a/{id}/b', 'one', 'o', 's');
        $b = new Route('GET', '/a/{name}/b', 'two', 'o', 's');

        self::assertSame($a->shape(), $b->shape());
        self::assertSame('/a/{}/b', $a->shape());
        self::assertSame('/', (new Route('GET', '/', 'root', 'o', 's'))->shape());
    }

    #[Test]
    public function errorCodesAreOwnedByCore(): void
    {
        foreach (HttpErrorCode::cases() as $case) {
            self::assertSame('charta/core', $case->owner());
        }
    }
}
