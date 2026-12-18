<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Database;

use ChartaVacua\Core\Application;
use ChartaVacua\Core\DatabaseReadiness;
use ChartaVacua\Core\MigrationService;
use ChartaVacua\Core\ReadyzHandler;
use ChartaVacua\Http\HttpProblem;
use ChartaVacua\Kernel\Lifecycle\JsonFileComponentStateStore;
use ChartaVacua\Tests\Fixtures\Core\ProjectRoot;
use ChartaVacua\Tests\TestSecretKey;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/TestDatabase.php';
require_once __DIR__ . '/MigrationRoot.php';
require_once __DIR__ . '/../core/Support.php';

/**
 * `/readyz` and the migrate commands through the composition root, with a real
 * engine. Concrete classes name the engine.
 */
abstract class ReadinessCases extends TestCase
{
    private ?TestDatabase $db = null;
    private ProjectRoot $project;

    abstract protected static function dsnVariable(): string;

    protected function setUp(): void
    {
        $this->db = TestDatabase::create(static::dsnVariable());
        $this->project = new ProjectRoot();
    }

    protected function tearDown(): void
    {
        $this->db?->drop();
        $this->project->remove();
        $this->db = null;
    }

    /**
     * @return array<string, string>
     */
    private function env(): array
    {
        $db = $this->db ?? throw new \LogicException('No database.');

        return [
            'CHARTA_DATABASE__HOST' => $db->host(),
            'CHARTA_DATABASE__PORT' => (string) $db->port(),
            'CHARTA_DATABASE__NAME' => $db->name,
            'CHARTA_DATABASE__USER' => $db->user(),
            'CHARTA_DATABASE__PASSWORD' => $db->password(),
        ];
    }

    /** @param array<string, string> $env */
    private function app(array $env): Application
    {
        return new Application($this->project->dir, [...TestSecretKey::env(), ...$env], static function (string $line): void {});
    }

    /**
     * @param list<string> $argv
     * @param array<string, string> $env
     *
     * @return array{int, string, string}
     */
    private function cli(array $argv, array $env): array
    {
        $out = fopen('php://memory', 'w+b');
        $err = fopen('php://memory', 'w+b');
        self::assertIsResource($out);
        self::assertIsResource($err);
        $code = $this->app($env)->runCli($argv, $out, $err);
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    #[Test]
    public function readyzIsReadyWhenTheDatabaseIsConfiguredReachableAndMigrated(): void
    {
        [$code] = $this->cli(['migrate'], $this->env());
        self::assertSame(0, $code);

        $response = $this->app($this->env())->handleHttp(new ServerRequest('GET', '/readyz'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"status":"ready"}', (string) $response->getBody());
    }

    #[Test]
    public function readyzIsNotReadyWhenTheDatabaseIsUnreachable(): void
    {
        $env = [...$this->env(), 'CHARTA_DATABASE__PORT' => '1', 'CHARTA_DATABASE__PASSWORD' => 'pw-secret-x'];

        $response = $this->app($env)->handleHttp(new ServerRequest('GET', '/readyz'));

        self::assertSame(503, $response->getStatusCode());
        self::assertStringNotContainsString('pw-secret-x', (string) $response->getBody());
    }

    #[Test]
    public function readyzIsNotReadyWhenOnlyTheHostIsConfigured(): void
    {
        $response = $this->app(['CHARTA_DATABASE__HOST' => '127.0.0.1'])->handleHttp(new ServerRequest('GET', '/readyz'));

        self::assertSame(503, $response->getStatusCode());
    }

    #[Test]
    public function readyzIsNotReadyWhenTheContentMigrationIsPending(): void
    {
        $response = $this->app($this->env())->handleHttp(new ServerRequest('GET', '/readyz'));

        self::assertSame(503, $response->getStatusCode());
    }

    #[Test]
    public function readyzNeedsTheDatabaseBecauseACoreModuleShipsMigrations(): void
    {
        // Since charta/content ships migration files, an installation without
        // database configuration is not ready (ADR-023 section 6). The old
        // "nothing to check" meaning is covered at MigrationService level.
        $response = $this->app([])->handleHttp(new ServerRequest('GET', '/readyz'));

        self::assertSame(503, $response->getStatusCode());
    }

    #[Test]
    public function theHandlerAnswers503WhileAMigrationIsPendingAndBodyStaysStatusOnly(): void
    {
        $root = new MigrationRoot();
        try {
            $root->file('0001_a.sql', 'CREATE TABLE a (id int);');
            $db = $this->db ?? throw new \LogicException('No database.');
            $service = new MigrationService($db->settings(), $root->root);
            $factory = new Psr17Factory();
            $handler = new ReadyzHandler(new JsonFileComponentStateStore($this->project->stateDir()), $factory, $factory, new DatabaseReadiness($service));

            try {
                $handler->handle(new ServerRequest('GET', '/readyz'));
                self::fail('Expected HttpProblem.');
            } catch (HttpProblem $e) {
                self::assertSame(503, $e->status);
            }

            $service->forMigration()->migrate();
            $response = $handler->handle(new ServerRequest('GET', '/readyz'));

            self::assertSame(200, $response->getStatusCode());
            self::assertSame('{"status":"ready"}', (string) $response->getBody());
        } finally {
            $root->remove();
        }
    }

    #[Test]
    public function migrateCommandsFailWithExit78WithoutDatabaseConfiguration(): void
    {
        foreach (['migrate', 'migrate:status'] as $name) {
            [$code, , $err] = $this->cli([$name], []);

            self::assertSame(78, $code, $name);
            self::assertStringContainsString('database.host', $err);
            self::assertStringContainsString('database.name', $err);
        }
    }

    #[Test]
    public function migrateCommandsWorkThroughTheComposition(): void
    {
        [$code, $out] = $this->cli(['migrate:status'], $this->env());
        self::assertSame(0, $code);
        self::assertMatchesRegularExpression('/charta\/content\s+0001\s+create_content\s+pending/', $out);

        [$code, $out] = $this->cli(['migrate'], $this->env());
        self::assertSame(0, $code);
        self::assertStringContainsString('Applied charta/content', $out);

        [$code, $out] = $this->cli(['migrate'], $this->env());
        self::assertSame(0, $code);
        self::assertStringContainsString('No pending migrations.', $out);

        [, $out] = $this->cli(['list'], $this->env());
        self::assertStringContainsString('migrate:status', $out);
    }

    #[Test]
    public function migrateWithAnUnreachableDatabaseExitsOneWithTheCodeOnly(): void
    {
        [$code, , $err] = $this->cli(['migrate'], [...$this->env(), 'CHARTA_DATABASE__PORT' => '1', 'CHARTA_DATABASE__PASSWORD' => 'pw-secret-x']);

        self::assertSame(1, $code);
        self::assertStringContainsString('database.connection_failed', $err);
        self::assertStringNotContainsString('pw-secret-x', $err);
    }
}
