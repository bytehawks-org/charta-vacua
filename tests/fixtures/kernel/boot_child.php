<?php

declare(strict_types=1);

// Child process for the fault isolation tests (tests/integration/Kernel).
// Usage: php boot_child.php <stateDir> <markerTtl> <coreManifest> [<moduleManifest>...]
// It boots a kernel whose modules misbehave according to their ID and prints
// the outcome per component as JSON. Synthetic fixture, no network.

use ChartaVacua\Kernel\Bootstrap\Kernel;
use ChartaVacua\Kernel\Lifecycle\JsonFileComponentStateStore;
use ChartaVacua\Kernel\Module\Manifest;
use ChartaVacua\Kernel\Module\ModuleInterface;
use ChartaVacua\Tests\Fixtures\Kernel\ClosureModule;

require dirname(__DIR__, 3) . '/vendor/autoload.php';
require __DIR__ . '/Support.php';

ini_set('memory_limit', '64M');
ini_set('display_errors', '0');

$args = $_SERVER['argv'] ?? [];
if (!is_array($args) || count($args) < 4) {
    fwrite(STDERR, "Missing arguments.\n");
    exit(2);
}
$args = array_map(static fn(mixed $value): string => is_string($value) ? $value : '', array_values($args));
$stateDir = $args[1];
$ttl = (int) $args[2];
$corePath = $args[3];
$paths = array_slice($args, 4);

$factory = static function (Manifest $manifest): ModuleInterface {
    return match ($manifest->id->value) {
        // Memory exhaustion while registering: an uncatchable fatal error.
        'acme/oom' => new ClosureModule(static function (): void {
            $hold = [];
            for ($i = 0; $i < 1_000_000; $i++) {
                $hold[] = str_repeat('x', 1_000_000);
            }
        }),
        // Blocks inside register(); the parent kills the process (SIGKILL).
        'acme/sleep' => new ClosureModule(static function (): void {
            sleep(30);
        }),
        default => new ClosureModule(),
    };
};

$kernel = new Kernel(
    ['charta/child-core' => $corePath],
    $paths,
    new JsonFileComponentStateStore($stateDir),
    $stateDir,
    markerTtl: $ttl,
    kernelVersion: '0.1.0',
    entrypointFactory: $factory,
);
$booted = $kernel->boot();

$out = [];
foreach ($booted->report->components as $id => $component) {
    $out[$id] = $component->outcome->value;
}
echo json_encode($out, JSON_THROW_ON_ERROR);
