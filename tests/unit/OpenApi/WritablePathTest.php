<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\OpenApi;

use ChartaVacua\Core\Application;
use ChartaVacua\Tests\Fixtures\Core\ProjectRoot;
use ChartaVacua\Tests\Fixtures\Database\MigratedDatabase;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/core/Support.php';
require_once __DIR__ . '/../../fixtures/database/MigratedDatabase.php';

/**
 * ADR-009 (File system layout) and TM-28: the M0 runtime writes only below `var/`.
 *
 * Method: take a snapshot of every path of a temporary project root (type, size,
 * content hash, mtime in nanoseconds), run the boot, HTTP requests and recovery
 * commands, take a second snapshot, and require that every added or changed path
 * is `var` or below it.
 */
#[CoversNothing]
final class WritablePathTest extends TestCase
{
    private ProjectRoot $root;
    private ?MigratedDatabase $database = null;

    protected function setUp(): void
    {
        $this->root = new ProjectRoot();
        file_put_contents($this->root->dir . '/config/charta.json', '{"i18n":{"default_locale":"en","supported_locales":["en","it"]}}');
        $this->root->extension('good', 'acme/good', 'ChartaVacua\\Tests\\Fixtures\\Core\\GoodModule');
    }

    protected function tearDown(): void
    {
        $this->database?->drop();
        $this->database = null;
        $this->root->remove();
    }

    /**
     * @return array<string, string> relative path => fingerprint
     */
    private function snapshot(): array
    {
        $result = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterator as $info) {
            \assert($info instanceof \SplFileInfo);
            $relative = substr($info->getPathname(), strlen($this->root->dir) + 1);
            $stat = lstat($info->getPathname());
            $result[$relative] = $info->isFile() ? hash_file('sha256', $info->getPathname()) . ':' . ($stat['mtime'] ?? 0) : 'dir';
        }

        return $result;
    }

    /**
     * @param array<string, string> $before
     * @param array<string, string> $after
     *
     * @return list<string>
     */
    private static function changedOutsideVar(array $before, array $after): array
    {
        $changed = [];
        foreach ($after as $path => $fingerprint) {
            if (($before[$path] ?? null) !== $fingerprint && $path !== 'var' && !str_starts_with($path, 'var/')) {
                $changed[] = $path;
            }
        }
        foreach (array_keys($before) as $path) {
            if (!isset($after[$path]) && $path !== 'var' && !str_starts_with($path, 'var/')) {
                $changed[] = $path;
            }
        }

        return $changed;
    }

    #[Test]
    public function bootRequestsAndRecoveryCommandsWriteOnlyBelowVar(): void
    {
        // `/readyz` needs a migrated database (ADR-023 section 6). It is created before the first snapshot.
        $this->database = MigratedDatabase::create();
        $before = $this->snapshot();
        $app = new Application($this->root->dir, $this->database->env(), static function (string $line): void {});

        self::assertSame(200, $app->handleHttp(new ServerRequest('GET', '/healthz'))->getStatusCode());
        self::assertSame(200, $app->handleHttp(new ServerRequest('GET', '/readyz'))->getStatusCode());
        self::assertSame(404, $app->handleHttp(new ServerRequest('GET', '/nope'))->getStatusCode());
        foreach ([['component:list'], ['component:install', 'acme/good'], ['component:enable', 'acme/good'], ['list']] as $argv) {
            $out = fopen('php://memory', 'w+b');
            $err = fopen('php://memory', 'w+b');
            self::assertIsResource($out);
            self::assertIsResource($err);
            $app->runCli($argv, $out, $err);
        }
        self::assertSame(200, $app->handleHttp(new ServerRequest('GET', '/readyz'))->getStatusCode());

        $after = $this->snapshot();

        self::assertDirectoryExists($this->root->dir . '/var', 'The runtime must have written its state below var/.');
        self::assertSame([], self::changedOutsideVar($before, $after));
    }

    #[Test]
    public function theDetectorFindsAWriteOutsideVar(): void
    {
        $before = $this->snapshot();
        file_put_contents($this->root->dir . '/config/stray.txt', 'x');
        file_put_contents($this->root->dir . '/var-evil', 'x');

        $changed = self::changedOutsideVar($before, $this->snapshot());
        sort($changed);

        self::assertSame(['config/stray.txt', 'var-evil'], $changed);
    }
}
