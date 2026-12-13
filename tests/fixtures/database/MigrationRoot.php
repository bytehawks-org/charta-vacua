<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Database;

/**
 * A temporary module root with a `migrations/pgsql/` directory.
 */
final class MigrationRoot
{
    public readonly string $root;

    public function __construct()
    {
        $this->root = sys_get_temp_dir() . '/charta-mig-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/migrations/pgsql', 0777, true);
    }

    public function file(string $name, string $sql): void
    {
        file_put_contents($this->root . '/migrations/pgsql/' . $name, $sql);
    }

    public function remove(): void
    {
        $dir = $this->root . '/migrations/pgsql';
        foreach (array_diff((array) scandir($dir), ['.', '..']) as $entry) {
            unlink($dir . '/' . $entry);
        }
        rmdir($dir);
        rmdir($this->root . '/migrations');
        rmdir($this->root);
    }
}
