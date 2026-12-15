<?php

declare(strict_types=1);

// Shared fixtures for the composition root tests. Loaded with require_once
// (the tests/ tree does not follow PSR-4 directory case).

namespace ChartaVacua\Tests\Fixtures\Core;

use ChartaVacua\Cli\Command;
use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\Output;
use ChartaVacua\Http\Route;
use ChartaVacua\Kernel\Container\Container;
use ChartaVacua\Kernel\Module\ModuleContext;
use ChartaVacua\Kernel\Module\ModuleInterface;
use ChartaVacua\Kernel\Module\ModuleRegistration;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * A readiness probe for tests without a database: ready, or failing with a
 * message that the response must never show.
 */
final class FakeReadiness implements \ChartaVacua\Core\ReadinessProbe
{
    public function __construct(public bool $ready = true) {}

    public function assertReady(): void
    {
        if (!$this->ready) {
            throw new \RuntimeException('secret-probe-detail');
        }
    }
}

/**
 * Counts module instances: the recovery path must never create one.
 */
final class Counter
{
    public static int $instances = 0;
}

final class PingHandler implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(200, ['Content-Type' => 'text/plain'], 'pong');
    }
}

final class ThrowingHandler implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        throw new \RuntimeException('secret-value-123');
    }
}

final class HelloCommand implements Command
{
    public function name(): string
    {
        return 'ext:hello';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition('core.cli.label.help_summary');
    }

    public function run(Input $input, Output $output): int
    {
        $output->line('hello from extension');

        return 0;
    }
}

/** Contributes a route, a command and a service. */
final class GoodModule implements ModuleInterface
{
    public function __construct()
    {
        ++Counter::$instances;
    }

    public function register(ModuleRegistration $registration): void
    {
        $registration->singleton('good.ping', static fn(Container $c): PingHandler => new PingHandler());
        $registration->singleton('good.throw', static fn(Container $c): ThrowingHandler => new ThrowingHandler());
        $registration->contribute('http.routes', 'ping', new Route('GET', '/ext/ping', 'good.ping', 'acme/good', 'good.ping'));
        $registration->contribute('http.routes', 'throw', new Route('GET', '/ext/throw', 'good.throw', 'acme/good', 'good.throw'));
        $registration->contribute('cli.commands', 'hello', new HelloCommand());
    }

    public function boot(ModuleContext $context): void {}
}

final class BrokenModule implements ModuleInterface
{
    public function __construct()
    {
        ++Counter::$instances;
    }

    public function register(ModuleRegistration $registration): void
    {
        throw new \RuntimeException('broken on register');
    }

    public function boot(ModuleContext $context): void {}
}

/**
 * Temporary project root: `config/`, `extensions/`, `var/`.
 */
final class ProjectRoot
{
    public readonly string $dir;

    public function __construct()
    {
        $this->dir = sys_get_temp_dir() . '/charta-root-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/extensions', 0700, true);
        mkdir($this->dir . '/config', 0700, true);
    }

    public function config(string $json): void
    {
        file_put_contents($this->dir . '/config/charta.json', $json);
    }

    public function extension(string $dirName, string $id, string $entrypoint): void
    {
        mkdir($this->dir . '/extensions/' . $dirName, 0700, true);
        file_put_contents($this->dir . '/extensions/' . $dirName . '/module.json', json_encode([
            'manifest' => 1,
            'id' => $id,
            'version' => '0.1.0',
            'kind' => 'module',
            'entrypoint' => $entrypoint,
            'requires' => new \stdClass(),
        ], JSON_THROW_ON_ERROR));
    }

    public function rawExtension(string $dirName, string $content): void
    {
        mkdir($this->dir . '/extensions/' . $dirName, 0700, true);
        file_put_contents($this->dir . '/extensions/' . $dirName . '/module.json', $content);
    }

    public function stateDir(): string
    {
        return $this->dir . '/var/state';
    }

    public function remove(): void
    {
        self::rm($this->dir);
    }

    private static function rm(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff((scandir($path) !== false ? scandir($path) : []), ['.', '..']) as $entry) {
                self::rm($path . '/' . $entry);
            }
            rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            unlink($path);
        }
    }
}
