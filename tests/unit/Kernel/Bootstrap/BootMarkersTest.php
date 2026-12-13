<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Kernel\Bootstrap;

use ChartaVacua\Kernel\Bootstrap\BootMarkers;
use ChartaVacua\Kernel\Lifecycle\ComponentLifecycle;
use ChartaVacua\Kernel\Lifecycle\ComponentState;
use ChartaVacua\Kernel\Lifecycle\JsonFileComponentStateStore;
use ChartaVacua\Tests\Fixtures\Kernel\FixedClock;
use ChartaVacua\Tests\Fixtures\Kernel\Sandbox;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../fixtures/kernel/Support.php';

#[CoversClass(BootMarkers::class)]
final class BootMarkersTest extends TestCase
{
    private Sandbox $sandbox;
    private FixedClock $clock;
    private JsonFileComponentStateStore $store;
    private ComponentLifecycle $lifecycle;

    protected function setUp(): void
    {
        $this->sandbox = new Sandbox();
        $this->clock = new FixedClock();
        $this->store = new JsonFileComponentStateStore($this->sandbox->stateDir());
        $this->lifecycle = new ComponentLifecycle($this->store, $this->clock, []);
        foreach (['acme/a'] as $id) {
            $this->lifecycle->discover($id);
            $this->lifecycle->validate($id);
            $this->lifecycle->install($id);
            $this->lifecycle->enable($id);
        }
    }

    protected function tearDown(): void
    {
        $this->sandbox->remove();
    }

    private function markerAt(string $startedAt, int $mtime): string
    {
        $dir = $this->sandbox->stateDir() . '/boot';
        is_dir($dir) || mkdir($dir, 0700, true);
        $path = $dir . '/aaaaaaaaaaaaaaaa.json';
        file_put_contents($path, (string) json_encode(['component' => 'acme/a', 'phase' => 'boot', 'startedAt' => $startedAt]));
        touch($path, $mtime);

        return $path;
    }

    #[Test]
    public function futureDatedMarkerWithOldFileTimeIsStale(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $path = $this->markerAt('2099-01-01T00:00:00+00:00', $now - 3600);

        (new BootMarkers($this->sandbox->stateDir(), $this->clock, 60))->recover($this->lifecycle, []);

        self::assertFileDoesNotExist($path);
        self::assertSame(ComponentState::Failed, $this->store->get('acme/a')?->state);
    }

    #[Test]
    public function futureDatedMarkerWithFreshFileTimeIsKept(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $path = $this->markerAt('2099-01-01T00:00:00+00:00', $now);

        (new BootMarkers($this->sandbox->stateDir(), $this->clock, 60))->recover($this->lifecycle, []);

        self::assertFileExists($path);
        self::assertSame(ComponentState::Enabled, $this->store->get('acme/a')?->state);
    }

    #[Test]
    public function skewWithinTheAllowanceKeepsTheMarkerTime(): void
    {
        $now = $this->clock->now()->getTimestamp();
        // 30 s ahead is within the 60 s allowance: the stale file time must not be used.
        $path = $this->markerAt($this->clock->now()->modify('+30 seconds')->format(\DATE_ATOM), $now - 3600);

        (new BootMarkers($this->sandbox->stateDir(), $this->clock, 60))->recover($this->lifecycle, []);

        self::assertFileExists($path);
    }
}
