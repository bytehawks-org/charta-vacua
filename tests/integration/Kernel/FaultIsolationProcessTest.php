<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Kernel;

use ChartaVacua\Kernel\Clock\SystemClock;
use ChartaVacua\Kernel\Lifecycle\ComponentLifecycle;
use ChartaVacua\Kernel\Lifecycle\ComponentState;
use ChartaVacua\Kernel\Lifecycle\JsonFileComponentStateStore;
use ChartaVacua\Tests\Fixtures\Kernel\Sandbox;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/kernel/Support.php';

/**
 * Fault isolation across real PHP processes: fatal error (shutdown handler),
 * stale and fresh markers, and a killed process (marker fallback).
 * Each test runs a few short child processes.
 */
#[Group('process')]
#[CoversNothing]
final class FaultIsolationProcessTest extends TestCase
{
    private const string CORE = 'charta/child-core';

    private Sandbox $sandbox;
    private JsonFileComponentStateStore $store;
    private ComponentLifecycle $lifecycle;
    private string $corePath;

    /** @var list<resource> */
    private array $open = [];

    /** @var list<resource> */
    private array $processes = [];

    protected function setUp(): void
    {
        $this->sandbox = new Sandbox();
        $this->store = new JsonFileComponentStateStore($this->sandbox->stateDir());
        $this->lifecycle = new ComponentLifecycle($this->store, new SystemClock(), [self::CORE]);
        $this->corePath = $this->sandbox->manifest(self::CORE);
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            if (is_resource($process)) {
                proc_terminate($process, 9);
                proc_close($process);
            }
        }
        foreach ($this->open as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $this->sandbox->remove();
    }

    private function enabled(string $id): string
    {
        $this->lifecycle->discover($id);
        $this->lifecycle->validate($id);
        $this->lifecycle->install($id);
        $this->lifecycle->enable($id);

        return $this->sandbox->manifest($id);
    }

    /**
     * @param list<string> $paths
     *
     * @return array{resource, array<int, resource>}
     */
    private function spawn(int $ttl, array $paths): array
    {
        $script = dirname(__DIR__, 2) . '/fixtures/kernel/boot_child.php';
        $process = proc_open(
            [PHP_BINARY, $script, $this->sandbox->stateDir(), (string) $ttl, $this->corePath, ...$paths],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $this->processes[] = $process;
        foreach ($pipes as $pipe) {
            $this->open[] = $pipe;
        }

        return [$process, $pipes];
    }

    /**
     * Runs a child to completion.
     *
     * @param list<string> $paths
     *
     * @return array{int, array<string, string>} exit code and the outcomes the child printed
     */
    private function runChild(int $ttl, array $paths): array
    {
        [$process, $pipes] = $this->spawn($ttl, $paths);
        $stdout = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        $exit = proc_close($process);
        array_pop($this->processes);

        /** @var array<string, string> $outcomes */
        $outcomes = $stdout === '' ? [] : json_decode($stdout, true, 8, JSON_THROW_ON_ERROR);

        return [$exit, $outcomes];
    }

    private function state(string $id): ?ComponentState
    {
        return $this->store->get($id)?->state;
    }

    #[Test]
    public function fatalMemoryExhaustionInRegisterQuarantinesTheComponent(): void
    {
        $oom = $this->enabled('acme/oom');
        $ok = $this->enabled('acme/ok');

        [$exit] = $this->runChild(60, [$oom, $ok]);

        self::assertNotSame(0, $exit, 'The child died from a fatal error.');
        self::assertSame(ComponentState::Failed, $this->state('acme/oom'));
        self::assertSame('kernel.lifecycle.fatal_error', $this->store->get('acme/oom')?->reasonCode);
        self::assertSame(ComponentState::Enabled, $this->state('acme/ok'));
        self::assertSame([], Sandbox::entries($this->sandbox->stateDir() . '/boot'), 'The handler removed the marker.');

        // The next request boots without the quarantined component.
        [$exit2, $outcomes] = $this->runChild(60, [$oom, $ok]);
        self::assertSame(0, $exit2);
        self::assertSame('inactive', $outcomes['acme/oom']);
        self::assertSame('loaded', $outcomes['acme/ok']);
        self::assertSame('loaded', $outcomes[self::CORE]);
    }

    #[Test]
    public function staleMarkerQuarantinesTheComponentOnTheNextBoot(): void
    {
        $ok = $this->enabled('acme/ok');
        $this->writeMarker('0123456789abcdef', 'acme/ok', new \DateTimeImmutable('-1 hour'));

        [$exit, $outcomes] = $this->runChild(60, [$ok]);

        self::assertSame(0, $exit);
        self::assertSame(ComponentState::Failed, $this->state('acme/ok'));
        self::assertSame('kernel.lifecycle.stale_marker', $this->store->get('acme/ok')?->reasonCode);
        self::assertSame('inactive', $outcomes['acme/ok']);
        self::assertSame([], Sandbox::entries($this->sandbox->stateDir() . '/boot'));
    }

    #[Test]
    public function freshMarkerOfAnotherRequestIsLeftAloneAndTheComponentLoads(): void
    {
        $ok = $this->enabled('acme/ok');
        $this->writeMarker('fedcba9876543210', 'acme/ok', new \DateTimeImmutable('now'));

        [$exit, $outcomes] = $this->runChild(60, [$ok]);

        self::assertSame(0, $exit);
        self::assertSame(ComponentState::Enabled, $this->state('acme/ok'));
        self::assertSame('loaded', $outcomes['acme/ok']);
        self::assertSame(['fedcba9876543210.json'], Sandbox::entries($this->sandbox->stateDir() . '/boot'));
    }

    #[Test]
    public function killedProcessLeavesAMarkerThatQuarantinesTheComponentWhenStale(): void
    {
        $sleep = $this->enabled('acme/sleep');
        $ok = $this->enabled('acme/ok');
        [$process] = $this->spawn(60, [$sleep, $ok]);

        $bootDir = $this->sandbox->stateDir() . '/boot';
        $deadline = microtime(true) + 5.0;
        while (Sandbox::entries($bootDir) === [] && microtime(true) < $deadline) {
            usleep(20_000);
        }
        $markers = Sandbox::entries($bootDir);
        self::assertCount(1, $markers, 'The child wrote its marker before it blocked.');
        proc_terminate($process, 9);
        proc_close($process);
        array_pop($this->processes);

        // SIGKILL skips shutdown functions: the marker stays, the state is untouched.
        self::assertSame($markers, Sandbox::entries($bootDir));
        self::assertSame(ComponentState::Enabled, $this->state('acme/sleep'));

        // TTL 0 makes the marker stale at once; the next boot quarantines the component.
        [$exit, $outcomes] = $this->runChild(0, [$sleep, $ok]);
        self::assertSame(0, $exit);
        self::assertSame(ComponentState::Failed, $this->state('acme/sleep'));
        self::assertSame('kernel.lifecycle.stale_marker', $this->store->get('acme/sleep')?->reasonCode);
        self::assertSame('inactive', $outcomes['acme/sleep']);
        self::assertSame('loaded', $outcomes['acme/ok']);
        self::assertSame([], Sandbox::entries($bootDir));
    }

    private function writeMarker(string $name, string $component, \DateTimeImmutable $startedAt): void
    {
        $dir = $this->sandbox->stateDir() . '/boot';
        mkdir($dir, 0700, true);
        file_put_contents(
            sprintf('%s/%s.json', $dir, $name),
            json_encode(['component' => $component, 'phase' => 'register', 'startedAt' => $startedAt->format(\DATE_ATOM)], JSON_THROW_ON_ERROR),
        );
    }
}
