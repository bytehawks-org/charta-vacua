<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Core;

use ChartaVacua\Core\Application;
use ChartaVacua\Kernel\Clock\SystemClock;
use ChartaVacua\Kernel\Lifecycle\ComponentLifecycle;
use ChartaVacua\Kernel\Lifecycle\ComponentState;
use ChartaVacua\Kernel\Lifecycle\JsonFileComponentStateStore;
use ChartaVacua\Tests\Fixtures\Core\ProjectRoot;
use ChartaVacua\Tests\Fixtures\Core\FakeReadiness;
use ChartaVacua\Tests\TestSecretKey;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/core/Support.php';

/**
 * HTTP side of the composition root, on a temporary project root.
 */
#[CoversNothing]
final class ApplicationHttpTest extends TestCase
{
    private ProjectRoot $root;
    private FakeReadiness $readiness;

    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        $this->root = new ProjectRoot();
        $this->readiness = new FakeReadiness();
        $this->log = [];
    }

    protected function tearDown(): void
    {
        $this->root->remove();
    }

    /**
     * @param array<string, string> $env
     */
    private function app(array $env = []): Application
    {
        return new Application($this->root->dir, [...TestSecretKey::env(), ...$env], function (string $line): void {
            $this->log[] = $line;
        }, $this->readiness);
    }

    private function enable(string $id): void
    {
        $store = new JsonFileComponentStateStore($this->root->stateDir());
        $lifecycle = new ComponentLifecycle($store, new SystemClock(), ['charta/core']);
        $lifecycle->discover($id);
        $lifecycle->validate($id);
        $lifecycle->install($id);
        $lifecycle->enable($id);
    }

    #[Test]
    public function healthzAnswersWithoutBootEvenWithInvalidConfig(): void
    {
        $response = $this->app(['CHARTA_I18N__DEFAULT_LOCALE' => 'zz9'])->handleHttp(new ServerRequest('GET', '/healthz'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"status":"ok"}', (string) $response->getBody());
        self::assertDirectoryDoesNotExist($this->root->stateDir());
    }

    #[Test]
    public function readyzIsReady(): void
    {
        $response = $this->app([])->handleHttp(new ServerRequest('GET', '/readyz'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"status":"ready"}', (string) $response->getBody());
        self::assertNotSame('', $response->getHeaderLine('X-Request-Id'));
        self::assertSame('en', $response->getHeaderLine('Content-Language'));
    }

    #[Test]
    public function readyzReportsUnavailableWhenTheProbeFails(): void
    {
        $this->readiness->ready = false;

        $response = $this->app()->handleHttp(new ServerRequest('GET', '/readyz'));

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $body = (string) $response->getBody();
        self::assertStringContainsString('"code":"kernel.unavailable"', $body);
        self::assertStringNotContainsString('secret-probe-detail', $body);
    }

    #[Test]
    public function readyzReportsUnavailableWhenTheStateStoreBreaksAfterBoot(): void
    {
        $app = $this->app([]);
        self::assertSame(200, $app->handleHttp(new ServerRequest('GET', '/readyz'))->getStatusCode());
        mkdir($this->root->stateDir(), 0700, true);
        file_put_contents($this->root->stateDir() . '/components.json', '{broken');

        $response = $app->handleHttp(new ServerRequest('GET', '/readyz'));

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $body = (string) $response->getBody();
        self::assertStringContainsString('"code":"kernel.unavailable"', $body);
        self::assertStringNotContainsString('components.json', $body);
    }

    #[Test]
    public function unknownPathIsLocalizedByAcceptLanguage(): void
    {
        $this->root->config('{"i18n":{"default_locale":"en","supported_locales":["en","it"]}}');
        $app = $this->app();

        $en = $app->handleHttp(new ServerRequest('GET', '/nope'));
        $it = $app->handleHttp(new ServerRequest('GET', '/nope', ['Accept-Language' => 'it']));

        self::assertSame(404, $en->getStatusCode());
        self::assertSame('application/problem+json', $en->getHeaderLine('Content-Type'));
        self::assertSame('en', $en->getHeaderLine('Content-Language'));
        self::assertSame('it', $it->getHeaderLine('Content-Language'));
        /** @var array{title: string, code: string, correlationId: string} $enBody */
        $enBody = json_decode((string) $en->getBody(), true, flags: JSON_THROW_ON_ERROR);
        /** @var array{title: string, code: string} $itBody */
        $itBody = json_decode((string) $it->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('http.not_found', $enBody['code']);
        self::assertNotSame($enBody['title'], $itBody['title']);
        self::assertSame($en->getHeaderLine('X-Request-Id'), $enBody['correlationId']);
    }

    #[Test]
    public function wrongMethodGivesAllowHeader(): void
    {
        $response = $this->app()->handleHttp(new ServerRequest('POST', '/readyz'));

        self::assertSame(405, $response->getStatusCode());
        self::assertStringContainsString('GET', $response->getHeaderLine('Allow'));
    }

    #[Test]
    public function invalidConfigurationGivesFixedBodyWithoutValues(): void
    {
        $app = $this->app(['CHARTA_I18N__DEFAULT_LOCALE' => 'zz9-secret']);

        $response = $app->handleHttp(new ServerRequest('GET', '/readyz'));

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        self::assertSame('{"status":503,"code":"kernel.unavailable"}', (string) $response->getBody());
        self::assertStringContainsString('kernel.config.not_allowed_value:i18n.default_locale', implode("\n", $this->log));
        self::assertStringNotContainsString('secret', implode("\n", $this->log));
    }

    #[Test]
    public function unusableStateStoreGivesFixedBodyWithoutComponentId(): void
    {
        mkdir($this->root->stateDir(), 0700, true);
        file_put_contents($this->root->stateDir() . '/components.json', '{broken');

        $response = $this->app()->handleHttp(new ServerRequest('GET', '/readyz'));

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('{"status":503,"code":"kernel.unavailable"}', (string) $response->getBody());
        self::assertStringNotContainsString('charta/core', (string) $response->getBody());
        self::assertFalse($response->hasHeader('X-Request-Id'));
    }

    #[Test]
    public function failingExtensionIsReportedFailedWhileTheApplicationServes(): void
    {
        $this->root->extension('good', 'acme/good', \ChartaVacua\Tests\Fixtures\Core\GoodModule::class);
        $this->root->extension('broken', 'acme/broken', \ChartaVacua\Tests\Fixtures\Core\BrokenModule::class);
        $this->enable('acme/good');
        $this->enable('acme/broken');
        $app = $this->app([]);

        self::assertSame(200, $app->handleHttp(new ServerRequest('GET', '/readyz'))->getStatusCode());
        $ping = $app->handleHttp(new ServerRequest('GET', '/ext/ping'));
        self::assertSame(200, $ping->getStatusCode());
        self::assertSame('pong', (string) $ping->getBody());

        $store = new JsonFileComponentStateStore($this->root->stateDir());
        self::assertSame(ComponentState::Failed, $store->get('acme/broken')?->state);
        self::assertSame(ComponentState::Enabled, $store->get('acme/good')?->state);
        self::assertStringContainsString('component=acme/broken outcome=failed', implode("\n", $this->log));
    }

    #[Test]
    public function disabledExtensionRegistersNoRoute(): void
    {
        $this->root->extension('good', 'acme/good', \ChartaVacua\Tests\Fixtures\Core\GoodModule::class);

        $response = $this->app()->handleHttp(new ServerRequest('GET', '/ext/ping'));

        self::assertSame(404, $response->getStatusCode());
    }

    #[Test]
    public function unhandledExceptionGivesProblemWithoutSecretAndOneLogLine(): void
    {
        $this->root->extension('good', 'acme/good', \ChartaVacua\Tests\Fixtures\Core\GoodModule::class);
        $this->enable('acme/good');

        $response = $this->app()->handleHttp(new ServerRequest('GET', '/ext/throw', ['X-Request-Id' => 'req-12345678']));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('req-12345678', $response->getHeaderLine('X-Request-Id'));
        self::assertStringNotContainsString('secret-value-123', (string) $response->getBody());
        $joined = implode("\n", $this->log);
        self::assertStringContainsString('charta.http unhandled correlation=req-12345678 class=RuntimeException', $joined);
        self::assertStringNotContainsString('secret-value-123', $joined);
    }
}
