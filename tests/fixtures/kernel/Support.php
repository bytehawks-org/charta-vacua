<?php

declare(strict_types=1);

// Shared test doubles for kernel tests. Loaded with require_once because the
// tests/ tree does not follow PSR-4 directory case (tests/unit vs Tests\Unit).

namespace ChartaVacua\Tests\Fixtures\Kernel;

use ChartaVacua\Kernel\Clock\Clock;
use ChartaVacua\Kernel\Module\ModuleContext;
use ChartaVacua\Kernel\Module\ModuleInterface;
use ChartaVacua\Kernel\Module\ModuleRegistration;

final class FixedClock implements Clock
{
    public function __construct(private \DateTimeImmutable $now = new \DateTimeImmutable('2026-12-13T10:00:00+00:00')) {}

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    public function advance(int $seconds): void
    {
        $this->now = $this->now->modify(sprintf('%+d seconds', $seconds));
    }
}

/**
 * Module whose register and boot behavior is given by closures.
 */
final class ClosureModule implements ModuleInterface
{
    public function __construct(
        private readonly ?\Closure $onRegister = null,
        private readonly ?\Closure $onBoot = null,
    ) {}

    public function register(ModuleRegistration $registration): void
    {
        if ($this->onRegister !== null) {
            ($this->onRegister)($registration);
        }
    }

    public function boot(ModuleContext $context): void
    {
        if ($this->onBoot !== null) {
            ($this->onBoot)($context);
        }
    }
}

/**
 * Temporary directory with helpers to write manifests and state files.
 */
final class Sandbox
{
    public readonly string $dir;

    public function __construct()
    {
        $dir = sys_get_temp_dir() . '/charta-kernel-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $this->dir = $dir;
    }

    public function stateDir(): string
    {
        return $this->dir . '/state';
    }

    /**
     * @param array<string, string> $requires
     */
    public function manifest(string $id, array $requires = [], string $version = '0.1.0'): string
    {
        $path = sprintf('%s/m-%s.json', $this->dir, str_replace('/', '_', $id));
        $json = json_encode([
            'manifest' => 1,
            'id' => $id,
            'version' => $version,
            'kind' => 'module',
            'entrypoint' => 'Fixture\\Module',
            'requires' => (object) $requires,
        ], JSON_THROW_ON_ERROR);
        file_put_contents($path, $json);

        return $path;
    }

    public function raw(string $name, string $content): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, $content);

        return $path;
    }

    public function remove(): void
    {
        self::rm($this->dir);
    }

    /**
     * Sorted names in a directory, without `.` and `..`; empty when it is missing.
     *
     * @return list<string>
     */
    public static function entries(string $dir): array
    {
        $names = is_dir($dir) ? scandir($dir) : false;
        if ($names === false) {
            return [];
        }
        $names = array_values(array_diff($names, ['.', '..']));
        sort($names);

        return $names;
    }

    private static function rm(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (self::entries($path) as $entry) {
                self::rm($path . '/' . $entry);
            }
            rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            unlink($path);
        }
    }
}
