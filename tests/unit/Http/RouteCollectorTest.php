<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Http;

use ChartaVacua\Http\HttpErrorCode;
use ChartaVacua\Http\MatchKind;
use ChartaVacua\Http\Route;
use ChartaVacua\Http\RouteCollector;
use ChartaVacua\Kernel\Registry\Contribution;
use ChartaVacua\Kernel\Registry\RegistrySet;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RouteCollector::class)]
final class RouteCollectorTest extends TestCase
{
    private static function registries(): RegistrySet
    {
        $registries = new RegistrySet();
        RouteCollector::define($registries);

        return $registries;
    }

    #[Test]
    public function buildsTheRouterFromActiveModules(): void
    {
        $registries = self::registries();
        $registries->addAll('charta/core', [new Contribution('http.routes', 'health', new Route('GET', '/healthz', 'health', 'charta/core', 'svc.health'))]);
        $registries->addAll('acme/blog', [new Contribution('http.routes', 'list', new Route('GET', '/api/v1/posts', 'posts.list', 'acme/blog', 'svc.posts'))]);
        $registries->freeze();

        $router = RouteCollector::build($registries);

        self::assertSame('health', $router->match('GET', '/healthz')->route?->operationId);
        self::assertSame('posts.list', $router->match('GET', '/api/v1/posts')->route?->operationId);
    }

    #[Test]
    public function theRoutesOfAFailedModuleDisappear(): void
    {
        $registries = self::registries();
        $registries->addAll('acme/blog', [new Contribution('http.routes', 'list', new Route('GET', '/posts', 'posts.list', 'acme/blog', 'svc'))]);
        $registries->freeze();
        $registries->deactivateOwner('acme/blog');

        self::assertSame(MatchKind::NotFound, RouteCollector::build($registries)->match('GET', '/posts')->kind);
    }

    #[Test]
    public function skipsAndReportsBadContributionsWithoutBreakingTheOthers(): void
    {
        $registries = self::registries();
        $registries->addAll('charta/core', [new Contribution('http.routes', 'health', new Route('GET', '/healthz', 'health', 'charta/core', 'svc'))]);
        $registries->addAll('acme/a', [
            new Contribution('http.routes', 'shadow', new Route('GET', '/healthz', 'a.shadow', 'acme/a', 'svc')),
            new Contribution('http.routes', 'dupop', new Route('GET', '/x', 'health', 'acme/a', 'svc')),
            new Contribution('http.routes', 'notaroute', 'oops'),
            new Contribution('http.routes', 'spoof', new Route('GET', '/spoof', 'a.spoof', 'charta/core', 'svc')),
            new Contribution('http.routes', 'ok', new Route('GET', '/ok', 'a.ok', 'acme/a', 'svc')),
        ]);
        $registries->freeze();
        $rejected = [];

        $router = RouteCollector::build($registries, static function (string $key, HttpErrorCode $code) use (&$rejected): void {
            $rejected[$key] = $code;
        });

        self::assertSame([
            'acme/a:shadow' => HttpErrorCode::RouteDuplicate,
            'acme/a:dupop' => HttpErrorCode::RouteDuplicateOperation,
            'acme/a:notaroute' => HttpErrorCode::RouteInvalid,
            'acme/a:spoof' => HttpErrorCode::RouteInvalid,
        ], $rejected);
        self::assertSame('health', $router->match('GET', '/healthz')->route?->operationId);
        self::assertSame('a.ok', $router->match('GET', '/ok')->route?->operationId);
        self::assertSame(MatchKind::NotFound, $router->match('GET', '/spoof')->kind);
    }
}
