<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\OpenApi;

use ChartaVacua\Kernel\Clock\SystemClock;
use ChartaVacua\Kernel\Lifecycle\ComponentLifecycle;
use ChartaVacua\Kernel\Lifecycle\JsonFileComponentStateStore;
use ChartaVacua\Tests\Fixtures\Core\GoodModule;
use ChartaVacua\Tests\Fixtures\Core\ProjectRoot;
use ChartaVacua\Tests\Fixtures\OpenApi\RouteSurface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/core/Support.php';
require_once __DIR__ . '/../../fixtures/openapi/RouteSurface.php';

/**
 * ADR-010 rev. 2, check 3: `http.routes` and the documented operations are the same set,
 * compared by method, path template, operationId and owner.
 */
#[CoversNothing]
final class RouteCoverageTest extends TestCase
{
    private ProjectRoot $root;

    protected function setUp(): void
    {
        $this->root = new ProjectRoot();
    }

    protected function tearDown(): void
    {
        $this->root->remove();
    }

    private function packages(): string
    {
        return dirname(__DIR__, 3) . '/packages';
    }

    #[Test]
    public function coreRoutesEqualTheDocumentedOperationsWithoutPreboot(): void
    {
        $routes = RouteSurface::routes($this->packages(), $this->root->stateDir());

        self::assertSame(['GET /readyz core.readyz charta/core'], $routes);
        self::assertSame($routes, RouteSurface::operations($this->packages()));
    }

    #[Test]
    public function aRouteWithoutDocumentationIsDetected(): void
    {
        $this->root->extension('good', 'acme/good', GoodModule::class);
        $lifecycle = new ComponentLifecycle(new JsonFileComponentStateStore($this->root->stateDir()), new SystemClock(), ['charta/core']);
        $lifecycle->discover('acme/good');
        $lifecycle->validate('acme/good');
        $lifecycle->install('acme/good');
        $lifecycle->enable('acme/good');

        $routes = RouteSurface::routes($this->packages(), $this->root->stateDir(), [$this->root->dir . '/extensions/good/module.json']);
        $operations = RouteSurface::operations($this->packages());

        self::assertSame(
            ['GET /ext/ping good.ping acme/good', 'GET /ext/throw good.throw acme/good'],
            array_values(array_diff($routes, $operations)),
        );
        self::assertSame([], array_diff($operations, $routes));
    }
}
