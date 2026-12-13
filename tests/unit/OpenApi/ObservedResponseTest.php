<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\OpenApi;

use ChartaVacua\Core\Application;
use ChartaVacua\Tests\Fixtures\Core\ProjectRoot;
use ChartaVacua\Tests\Fixtures\Database\MigratedDatabase;
use ChartaVacua\Tests\Fixtures\OpenApi\ContractValidator;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/core/Support.php';
require_once __DIR__ . '/../../fixtures/database/MigratedDatabase.php';
require_once __DIR__ . '/../../fixtures/openapi/ContractValidator.php';

/**
 * ADR-010 rev. 2, check 4: in-process responses match the committed document.
 */
#[CoversNothing]
final class ObservedResponseTest extends TestCase
{
    private ProjectRoot $root;
    private ?MigratedDatabase $database = null;
    private ContractValidator $contract;

    protected function setUp(): void
    {
        $this->root = new ProjectRoot();
        $this->contract = new ContractValidator(dirname(__DIR__, 3) . '/docs/api/openapi.json');
    }

    protected function tearDown(): void
    {
        $this->database?->drop();
        $this->database = null;
        $this->root->remove();
    }

    /**
     * The environment of a ready instance: `/readyz` needs a migrated database
     * because `charta/content` ships migrations (ADR-023 section 6).
     *
     * @return array<string, string>
     */
    private function readyEnv(): array
    {
        $this->database ??= MigratedDatabase::create();

        return $this->database->env();
    }

    /**
     * @param array<string, string> $env
     */
    private function app(array $env = []): Application
    {
        return new Application($this->root->dir, $env, static function (string $line): void {});
    }

    #[Test]
    public function healthzGetMatches(): void
    {
        $response = $this->app()->handleHttp(new ServerRequest('GET', '/healthz'));

        self::assertSame(200, $response->getStatusCode());
        $this->contract->assertDocumented('GET', '/healthz', $response);
    }

    #[Test]
    public function healthzHeadMatchesStatusAndContentType(): void
    {
        $response = $this->app()->handleHttp(new ServerRequest('HEAD', '/healthz'));

        self::assertSame(200, $response->getStatusCode());
        $this->contract->assertDocumented('GET', '/healthz', $response, checkBody: false);
    }

    #[Test]
    public function readyzMatches(): void
    {
        $response = $this->app($this->readyEnv())->handleHttp(new ServerRequest('GET', '/readyz'));

        self::assertSame(200, $response->getStatusCode());
        $this->contract->assertDocumented('GET', '/readyz', $response);
    }

    #[Test]
    public function readyzUnavailableMatchesTheProblemResponse(): void
    {
        $app = $this->app($this->readyEnv());
        self::assertSame(200, $app->handleHttp(new ServerRequest('GET', '/readyz'))->getStatusCode());
        mkdir($this->root->stateDir(), 0o700, true);
        file_put_contents($this->root->stateDir() . '/components.json', '{broken');

        $response = $app->handleHttp(new ServerRequest('GET', '/readyz'));

        self::assertSame(503, $response->getStatusCode());
        $this->contract->assertDocumented('GET', '/readyz', $response);
    }

    #[Test]
    public function unknownPathMatchesTheProblemResponse(): void
    {
        $response = $this->app()->handleHttp(new ServerRequest('GET', '/nope'));

        self::assertSame(404, $response->getStatusCode());
        $this->contract->assertProblem($response);
    }

    #[Test]
    public function wrongMethodMatchesTheProblemResponse(): void
    {
        $response = $this->app()->handleHttp(new ServerRequest('POST', '/readyz'));

        self::assertSame(405, $response->getStatusCode());
        $this->contract->assertDocumented('GET', '/readyz', $response);
    }

    #[Test]
    public function fixedBootFailureBodyMatchesTheProblemResponse(): void
    {
        $response = $this->app(['CHARTA_I18N__DEFAULT_LOCALE' => 'zz9'])->handleHttp(new ServerRequest('GET', '/readyz'));

        self::assertSame(503, $response->getStatusCode());
        $this->contract->assertDocumented('GET', '/readyz', $response);
    }

    #[Test]
    public function aMismatchIsDetected(): void
    {
        $response = $this->app()->handleHttp(new ServerRequest('GET', '/healthz'));
        $wrong = $response->withBody((new \Nyholm\Psr7\Factory\Psr17Factory())->createStream('{"status":"down"}'));

        $this->expectException(\PHPUnit\Framework\AssertionFailedError::class);
        $this->contract->assertDocumented('GET', '/healthz', $wrong);
    }
}
