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
    public function coreAndContentRoutesEqualTheDocumentedOperationsWithoutPreboot(): void
    {
        $routes = RouteSurface::routes($this->packages(), $this->root->stateDir());

        self::assertSame([
            'DELETE /api/v1/auth/mfa/totp identity.mfa.totp.disable charta/identity',
            'DELETE /api/v1/auth/tokens/{id} identity.token.revoke charta/identity',
            'DELETE /api/v1/contents/{id} content.delete charta/content',
            'DELETE /api/v1/users/{id}/tokens/{tokenId} identity.user.token.revoke charta/identity',
            'GET /api/docs core.api_docs.page charta/core',
            'GET /api/docs/swagger-initializer.js core.api_docs.initializer charta/core',
            'GET /api/docs/swagger-ui-bundle.js core.api_docs.bundle charta/core',
            'GET /api/docs/swagger-ui.css core.api_docs.stylesheet charta/core',
            'GET /api/openapi.json core.api_docs.document charta/core',
            'GET /api/v1/audit identity.audit.list charta/identity',
            'GET /api/v1/auth/session identity.session charta/identity',
            'GET /api/v1/auth/tokens identity.token.list charta/identity',
            'GET /api/v1/content-types content.type.list charta/content',
            'GET /api/v1/contents content.list charta/content',
            'GET /api/v1/contents/{id} content.get charta/content',
            'GET /api/v1/contents/{id}/preview content.preview charta/content',
            'GET /api/v1/contents/{id}/revisions content.revision.list charta/content',
            'GET /api/v1/contents/{id}/revisions/{number} content.revision.get charta/content',
            'GET /api/v1/roles identity.role.list charta/identity',
            'GET /api/v1/users identity.user.list charta/identity',
            'GET /api/v1/users/{id} identity.user.get charta/identity',
            'GET /api/v1/users/{id}/tokens identity.user.token.list charta/identity',
            'GET /readyz core.readyz charta/core',
            'PATCH /api/v1/users/{id} identity.user.update charta/identity',
            'POST /api/v1/auth/login identity.login charta/identity',
            'POST /api/v1/auth/logout identity.logout charta/identity',
            'POST /api/v1/auth/logout-all identity.logout_all charta/identity',
            'POST /api/v1/auth/mfa identity.mfa.verify charta/identity',
            'POST /api/v1/auth/mfa/recovery-codes identity.mfa.recovery_codes.regenerate charta/identity',
            'POST /api/v1/auth/mfa/totp identity.mfa.totp.begin charta/identity',
            'POST /api/v1/auth/mfa/totp/confirm identity.mfa.totp.confirm charta/identity',
            'POST /api/v1/auth/password identity.password.change charta/identity',
            'POST /api/v1/auth/password-reset identity.password.reset charta/identity',
            'POST /api/v1/auth/tokens identity.token.create charta/identity',
            'POST /api/v1/contents content.create charta/content',
            'POST /api/v1/contents/{id}/publish content.publish charta/content',
            'POST /api/v1/contents/{id}/revisions content.revision.create charta/content',
            'POST /api/v1/contents/{id}/unpublish content.unpublish charta/content',
            'POST /api/v1/users identity.user.create charta/identity',
            'POST /api/v1/users/{id}/mfa/reset identity.user.mfa.reset charta/identity',
            'POST /api/v1/users/{id}/password-reset identity.user.password_reset charta/identity',
            'PUT /api/v1/users/{id}/roles identity.user.roles.set charta/identity',
        ], $routes);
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
