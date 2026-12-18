<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Core;

use ChartaVacua\Core\ApiDocsResource;
use ChartaVacua\Core\Application;
use ChartaVacua\Kernel\Clock\SystemClock;
use ChartaVacua\Kernel\Lifecycle\ComponentLifecycle;
use ChartaVacua\Kernel\Lifecycle\JsonFileComponentStateStore;
use ChartaVacua\Tests\Fixtures\Content\ContentDatabase;
use ChartaVacua\Tests\Fixtures\Identity\IdentityKit;
use ChartaVacua\Tests\Fixtures\Kernel\FixedClock;
use ChartaVacua\Tests\Fixtures\OpenApi\Workspace;
use ChartaVacua\Kernel\Module\ModuleContext;
use ChartaVacua\Kernel\Module\ModuleInterface;
use ChartaVacua\Kernel\Module\ModuleRegistration;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

require_once __DIR__ . '/../content/ContentDatabase.php';
require_once __DIR__ . '/Support.php';
require_once __DIR__ . '/../kernel/Support.php';
require_once __DIR__ . '/../openapi/Workspace.php';
require_once __DIR__ . '/../identity/IdentityKit.php';

/** An extension module that contributes nothing, so several of them never collide on service IDs or routes. */
final class QuietExtensionModule implements ModuleInterface
{
    public function register(ModuleRegistration $registration): void {}

    public function boot(ModuleContext $context): void {}
}

/**
 * The served OpenAPI document and Swagger UI page (ADR-010 rev. 2, TM-14) against the real application and database.
 * Concrete classes name the engine.
 */
abstract class ApiDocsCases extends TestCase
{
    private const string ORIGIN = 'https://cms.example.com';
    private const string PASSWORD = 'correct horse battery staple';
    private const string ROOT = __DIR__ . '/../../..';

    private static ?ContentDatabase $db = null;

    private ProjectRoot $project;

    /** @var list<string> */
    private array $log = [];

    abstract protected static function dsnVariable(): string;

    public static function setUpBeforeClass(): void
    {
        self::$db = ContentDatabase::create(static::dsnVariable());
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->drop();
        self::$db = null;
    }

    protected function setUp(): void
    {
        $db = self::$db ?? throw new \LogicException('No database.');
        $db->clear();
        $this->log = [];
        $this->project = new ProjectRoot();
        $this->project->config('{"http": {"allowed_origins": ["' . self::ORIGIN . '"]}, "identity": {"mfa": {"required_roles": []}}}');
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    /**
     * @param array<string, string> $env
     */
    private function app(array $env = []): Application
    {
        $db = self::$db ?? throw new \LogicException('No database.');

        return new Application($this->project->dir, [
            ...$db->env(),
            ...$env,
            'CHARTA_IDENTITY__PASSWORD__ARGON2__MEMORY_COST' => '64',
            'CHARTA_IDENTITY__PASSWORD__ARGON2__TIME_COST' => '1',
            'CHARTA_IDENTITY__PASSWORD__ARGON2__THREADS' => '1',
        ], function (string $line): void {
            $this->log[] = $line;
        });
    }

    /**
     * @param array<string, string> $headers
     */
    private static function get(Application $app, string $path, array $headers = []): ResponseInterface
    {
        return $app->handleHttp(new ServerRequest('GET', $path, $headers));
    }

    /**
     * Logs in a user with the given role (created on first use) and returns the credential headers.
     *
     * @return array<string, string>
     */
    private function headersFor(Application $app, string $role): array
    {
        $db = self::$db ?? throw new \LogicException('No database.');
        $name = 'user_' . $role;
        if ($db->connection()->fetchOne('SELECT 1 AS present FROM cv_identity_user WHERE username = :name', ['name' => $name]) === null) {
            IdentityKit::useCases($db->connection(), new FixedClock())->createUser->execute($name, null, ucfirst($name), self::PASSWORD);
            $db->connection()->execute(
                'INSERT INTO cv_identity_user_role (user_id, role_key) SELECT id, :role FROM cv_identity_user WHERE username = :name',
                ['role' => $role, 'name' => $name],
            );
        }
        $response = $app->handleHttp(new ServerRequest('POST', '/api/v1/auth/login', ['Content-Type' => 'application/json'], json_encode(['username' => $name, 'password' => self::PASSWORD], JSON_THROW_ON_ERROR)));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return ['Cookie' => explode(';', $response->getHeaderLine('Set-Cookie'))[0]];
    }

    private static function vendored(string $name): string
    {
        return (string) file_get_contents(self::ROOT . '/packages/core/assets/' . $name);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function resources(): iterable
    {
        foreach (ApiDocsResource::cases() as $resource) {
            yield $resource->value => [$resource->path()];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonRoutes(): iterable
    {
        yield 'source map' => ['/api/docs/swagger-ui.css.map'];
        yield 'traversal' => ['/api/docs/../composer.json'];
        yield 'encoded traversal' => ['/api/docs/%2e%2e/composer.json'];
        yield 'double encoded traversal' => ['/api/docs/%252e%252e/composer.json'];
        yield 'license file' => ['/api/docs/LICENSE'];
        yield 'trailing slash' => ['/api/docs/'];
    }

    #[Test]
    #[DataProvider('resources')]
    public function anAnonymousCallerGets401(string $path): void
    {
        $response = self::get($this->app(), $path);

        self::assertSame(401, $response->getStatusCode());
        self::assertStringStartsWith('application/problem+json', $response->getHeaderLine('Content-Type'));
    }

    #[Test]
    #[DataProvider('resources')]
    public function aUserWithoutThePermissionGets403AndTheDenialIsAudited(string $path): void
    {
        $app = $this->app();
        foreach (['reader', 'author', 'editor'] as $role) {
            $response = self::get($app, $path, $this->headersFor($app, $role));

            self::assertSame(403, $response->getStatusCode(), $role . ' ' . $path);
            self::assertStringStartsWith('application/problem+json', $response->getHeaderLine('Content-Type'));
            self::assertStringNotContainsString('swagger', strtolower((string) $response->getBody()));
        }
        $db = self::$db ?? throw new \LogicException('No database.');
        $denied = $db->connection()->fetchOne("SELECT count(*) AS n FROM cv_identity_audit WHERE action = 'core.api_docs.read' AND outcome = 'denied'");
        self::assertNotNull($denied);
        self::assertGreaterThanOrEqual(3, (int) $denied['n']);
    }

    #[Test]
    public function theAdminGetsEveryResourceWithTheRightContentAndHeaders(): void
    {
        $app = $this->app();
        $admin = $this->headersFor($app, 'admin');

        $document = self::get($app, '/api/openapi.json', $admin);
        self::assertSame(200, $document->getStatusCode());
        self::assertSame('application/json', $document->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $document->getHeaderLine('Cache-Control'));
        // No extension is installed: the deployment document is the document of the release.
        self::assertSame(self::vendored('../../../docs/api/openapi.json'), (string) $document->getBody());

        $page = self::get($app, '/api/docs', $admin);
        self::assertSame(200, $page->getStatusCode());
        self::assertSame('text/html; charset=utf-8', $page->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $page->getHeaderLine('Cache-Control'));
        self::assertSame(
            "default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; font-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
            $page->getHeaderLine('Content-Security-Policy'),
        );
        self::assertSame(ApiDocsResource::PAGE_HTML, (string) $page->getBody());

        $assets = [
            '/api/docs/swagger-ui-bundle.js' => ['application/javascript; charset=utf-8', 'swagger-ui/swagger-ui-bundle.js'],
            '/api/docs/swagger-ui.css' => ['text/css; charset=utf-8', 'swagger-ui/swagger-ui.css'],
            '/api/docs/swagger-initializer.js' => ['application/javascript; charset=utf-8', 'swagger-initializer.js'],
        ];
        foreach ($assets as $path => [$type, $file]) {
            $response = self::get($app, $path, $admin);
            self::assertSame(200, $response->getStatusCode(), $path);
            self::assertSame($type, $response->getHeaderLine('Content-Type'), $path);
            self::assertSame('private, max-age=86400', $response->getHeaderLine('Cache-Control'), $path);
            self::assertFalse($response->hasHeader('Content-Security-Policy'), $path);
            self::assertSame(self::vendored($file), (string) $response->getBody(), $path);
        }
        foreach (ApiDocsResource::cases() as $resource) {
            $response = self::get($app, $resource->path(), $admin);
            self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'), $resource->value);
            self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'), $resource->value);
            if ($resource !== ApiDocsResource::Page) {
                self::assertFalse($response->hasHeader('Content-Security-Policy'), $resource->value);
            }
        }
    }

    #[Test]
    public function thePageHasNoInlineScriptNoHandlerAndNoExternalUrl(): void
    {
        $html = ApiDocsResource::PAGE_HTML;

        self::assertSame(0, preg_match('/<script(?![^>]*\ssrc=)[^>]*>/i', $html), 'inline script');
        self::assertSame(0, preg_match('/\son[a-z]+\s*=/i', $html), 'event handler');
        self::assertStringNotContainsString('http://', $html);
        self::assertStringNotContainsString('https://', $html);
        self::assertStringContainsString('<!doctype html>', $html);
        self::assertStringContainsString('<html lang="en">', $html);
        self::assertStringContainsString('<meta charset="utf-8">', $html);
        self::assertStringContainsString('<div id="swagger-ui"></div>', $html);
        self::assertStringContainsString('<link rel="stylesheet" href="/api/docs/swagger-ui.css">', $html);
        self::assertStringContainsString('<script src="/api/docs/swagger-ui-bundle.js"></script>', $html);
        self::assertStringContainsString('<script src="/api/docs/swagger-initializer.js"></script>', $html);
        $csp = ApiDocsResource::PAGE_CSP;
        foreach (['default-src \'none\'', 'script-src \'self\'', 'connect-src \'self\'', 'base-uri \'none\'', 'form-action \'none\'', 'frame-ancestors \'none\''] as $directive) {
            self::assertStringContainsString($directive, $csp);
        }
        self::assertStringNotContainsString('script-src \'self\' \'unsafe', $csp);
    }

    #[Test]
    public function theInitializerKeepsTheSecureSettingsAndStoresNothing(): void
    {
        $js = self::vendored('swagger-initializer.js');

        self::assertStringContainsString('validatorUrl: null', $js);
        self::assertStringContainsString('persistAuthorization: false', $js);
        self::assertStringContainsString('tryItOutEnabled: false', $js);
        self::assertStringContainsString("url: '/api/openapi.json'", $js);
        foreach (['localStorage', 'sessionStorage', 'fetch(', 'XMLHttpRequest'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $js);
        }
    }

    #[Test]
    #[DataProvider('nonRoutes')]
    public function otherPathsUnderTheDocsPrefixAre404ForAnAdminAndStay401ForAnonymous(string $path): void
    {
        $app = $this->app();
        $response = self::get($app, $path, $this->headersFor($app, 'admin'));

        self::assertSame(404, $response->getStatusCode(), $path);
        self::assertStringStartsWith('application/problem+json', $response->getHeaderLine('Content-Type'));
        self::assertSame(401, self::get($this->app(), $path)->getStatusCode(), $path);
        // The public flag opens only the five literal operations.
        self::assertSame(401, self::get($this->app(['CHARTA_HTTP__API_DOCS__PUBLIC' => 'true']), $path)->getStatusCode(), $path);
    }

    #[Test]
    #[DataProvider('resources')]
    public function thePublicFlagOpensEveryResourceAndSwitchesTheCacheHeaders(string $path): void
    {
        $app = $this->app(['CHARTA_HTTP__API_DOCS__PUBLIC' => 'true']);
        $response = self::get($app, $path);

        self::assertSame(200, $response->getStatusCode(), $path);
        $asset = str_starts_with($path, '/api/docs/');
        self::assertSame($asset ? 'public, max-age=86400' : 'public, max-age=300', $response->getHeaderLine('Cache-Control'), $path);
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));
        // A user without the permission is not refused either.
        self::assertSame(200, self::get($app, $path, $this->headersFor($app, 'reader'))->getStatusCode(), $path);
    }

    #[Test]
    public function aWrongMethodOnADocsPathIsRefused(): void
    {
        $app = $this->app();
        $response = $app->handleHttp(new ServerRequest('POST', '/api/openapi.json', $this->headersFor($app, 'admin') + ['Origin' => self::ORIGIN]));

        self::assertContains($response->getStatusCode(), [403, 405]);
    }

    /**
     * Installs and enables an extension with a fragment in a `extensions/<dir>` of the test project.
     *
     * @param array<string, mixed>|string $fragment
     */
    private function extension(string $dir, string $id, array|string $fragment, bool $enable = true): void
    {
        $this->project->extension($dir, $id, QuietExtensionModule::class);
        mkdir($this->project->dir . '/extensions/' . $dir . '/openapi', 0o700, true);
        file_put_contents($this->project->dir . '/extensions/' . $dir . '/openapi/api.json', is_string($fragment) ? $fragment : json_encode($fragment, JSON_THROW_ON_ERROR));
        if ($enable) {
            $lifecycle = new ComponentLifecycle(new JsonFileComponentStateStore($this->project->stateDir()), new SystemClock(), ['charta/core']);
            $lifecycle->discover($id);
            $lifecycle->validate($id);
            $lifecycle->install($id);
            $lifecycle->enable($id);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function documentAsAdmin(): array
    {
        $app = $this->app();
        $response = self::get($app, '/api/openapi.json', $this->headersFor($app, 'admin'));
        self::assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return array_combine(array_map(strval(...), array_keys($data)), $data);
    }

    /**
     * @param array<string, mixed> $document
     */
    private static function hasPath(array $document, string $path): bool
    {
        return is_array($document['paths'] ?? null) && array_key_exists($path, $document['paths']);
    }

    /**
     * @return list<string>
     */
    private function rejections(): array
    {
        return array_values(array_filter($this->log, static fn(string $line): bool => str_contains($line, 'charta.openapi fragment rejected')));
    }

    #[Test]
    public function anActiveExtensionFragmentIsServed(): void
    {
        $this->extension('good', 'acme/good', Workspace::extensionFragment('acme/good', '/api/v1/good/notes'));

        $document = $this->documentAsAdmin();

        self::assertTrue(self::hasPath($document, '/api/v1/good/notes'));
        self::assertTrue(self::hasPath($document, '/api/openapi.json'));
        self::assertSame([], $this->rejections());
    }

    #[Test]
    public function aDisabledOrNotInstalledExtensionIsAbsent(): void
    {
        $this->extension('good', 'acme/good', Workspace::extensionFragment('acme/good', '/api/v1/good/notes'));
        (new ComponentLifecycle(new JsonFileComponentStateStore($this->project->stateDir()), new SystemClock(), ['charta/core']))->disable('acme/good');
        $this->extension('other', 'acme/other', Workspace::extensionFragment('acme/other', '/api/v1/other/notes'), enable: false);

        $document = $this->documentAsAdmin();

        self::assertFalse(self::hasPath($document, '/api/v1/good/notes'));
        self::assertFalse(self::hasPath($document, '/api/v1/other/notes'));
        self::assertSame([], $this->rejections());
    }

    #[Test]
    public function aBrokenExtensionFragmentIsLeftOutAndLoggedOnceWithoutMessageOrPath(): void
    {
        $this->extension('good', 'acme/good', Workspace::extensionFragment('acme/good', '/api/v1/good/notes'));
        // The fragment claims another owner: rejected as a whole.
        $this->extension('broken', 'acme/broken', Workspace::extensionFragment('acme/someone-else', '/api/v1/broken/notes'));

        $document = $this->documentAsAdmin();

        self::assertTrue(self::hasPath($document, '/api/v1/good/notes'));
        self::assertFalse(self::hasPath($document, '/api/v1/broken/notes'));
        $lines = $this->rejections();
        self::assertCount(1, $lines);
        self::assertMatchesRegularExpression('/\Acharta\.openapi fragment rejected component=acme\/broken code=[a-z0-9_.]+\z/', $lines[0]);
        self::assertStringNotContainsString($this->project->dir, $lines[0]);
    }
}
