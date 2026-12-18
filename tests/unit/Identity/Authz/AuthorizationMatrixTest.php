<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity\Authz;

use ChartaVacua\Tests\Fixtures\Authz\AuthorizationMatrix;
use ChartaVacua\Tests\Fixtures\Core\ProjectRoot;
use ChartaVacua\Tests\Fixtures\OpenApi\RouteSurface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../fixtures/core/Support.php';
require_once __DIR__ . '/../../../fixtures/openapi/RouteSurface.php';
require_once __DIR__ . '/../../../fixtures/authz/AuthorizationMatrix.php';

/**
 * ADR-026 section 3: every route has an entry in the authorization matrix and every entry has a route.
 * A route without an entry fails the build (the negative test of every operation, Foundation section 9.1).
 */
#[CoversNothing]
final class AuthorizationMatrixTest extends TestCase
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

    /**
     * @return list<string> operationIds of the booted route table
     */
    private function operationIds(): array
    {
        return array_keys(AuthorizationMatrix::routesByOperation(RouteSurface::routes(dirname(__DIR__, 4) . '/packages', $this->root->stateDir())));
    }

    #[Test]
    public function everyRouteHasAnEntryAndEveryEntryHasARoute(): void
    {
        $matrix = AuthorizationMatrix::load();
        $covered = [...array_keys($matrix['operations']), ...$matrix['pending']];
        $routes = $this->operationIds();

        self::assertSame([], array_values(array_diff($routes, $covered)), 'Routes without a matrix entry.');
        self::assertSame([], array_values(array_diff($covered, $routes)), 'Matrix entries without a route.');
        self::assertSame(count($covered), count(array_unique($covered)), 'An operation is listed twice.');
    }

    #[Test]
    public function aMissingEntryIsDetected(): void
    {
        $matrix = AuthorizationMatrix::load();
        unset($matrix['operations']['identity.token.create']);

        self::assertSame(['identity.token.create'], AuthorizationMatrix::uncovered($matrix, $this->operationIds()));
    }

    #[Test]
    public function aStaleEntryIsDetected(): void
    {
        $matrix = AuthorizationMatrix::load();
        $matrix['operations']['identity.gone'] = 'public';

        self::assertSame(['identity.gone'], AuthorizationMatrix::stale($matrix, $this->operationIds()));
    }

    #[Test]
    public function noOperationIsPendingAnyMore(): void
    {
        self::assertSame([], AuthorizationMatrix::load()['pending']);
    }

    #[Test]
    public function aPermissionEntryNamesADeclaredShapeAndTwoDifferentRoles(): void
    {
        foreach (AuthorizationMatrix::load()['operations'] as $operationId => $entry) {
            if (is_string($entry)) {
                self::assertContains($entry, ['public', 'authenticated'], $operationId);
                continue;
            }
            self::assertMatchesRegularExpression('/\A[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\z/', $entry['permission'], $operationId);
            self::assertNotSame($entry['allowedRole'], $entry['deniedRole'], $operationId);
        }
    }
}
