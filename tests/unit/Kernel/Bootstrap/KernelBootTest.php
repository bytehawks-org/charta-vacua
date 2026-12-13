<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Kernel\Bootstrap;

use ChartaVacua\Kernel\Bootstrap\BootMarkers;
use ChartaVacua\Kernel\Bootstrap\BootPhase;
use ChartaVacua\Kernel\Bootstrap\ComponentOutcome;
use ChartaVacua\Kernel\Bootstrap\FaultGuard;
use ChartaVacua\Kernel\Bootstrap\Kernel;
use ChartaVacua\Kernel\Container\ContainerBuilder;
use ChartaVacua\Kernel\Container\ServiceResolver;
use ChartaVacua\Kernel\Lifecycle\ComponentLifecycle;
use ChartaVacua\Kernel\Lifecycle\ComponentState;
use ChartaVacua\Kernel\Lifecycle\JsonFileComponentStateStore;
use ChartaVacua\Kernel\Lifecycle\KernelBootFailed;
use ChartaVacua\Kernel\Lifecycle\LifecycleErrorCode;
use ChartaVacua\Kernel\Lifecycle\StateErrorCode;
use ChartaVacua\Kernel\Lifecycle\StateException;
use ChartaVacua\Kernel\Module\Manifest;
use ChartaVacua\Kernel\Module\ModuleContext;
use ChartaVacua\Kernel\Module\ModuleInterface;
use ChartaVacua\Kernel\Module\ModuleRegistration;
use ChartaVacua\Kernel\Registry\RegistrySet;
use ChartaVacua\Tests\Fixtures\Kernel\ClosureModule;
use ChartaVacua\Tests\Fixtures\Kernel\FixedClock;
use ChartaVacua\Tests\Fixtures\Kernel\Sandbox;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../fixtures/kernel/Support.php';

#[CoversClass(Kernel::class)]
#[CoversClass(BootMarkers::class)]
#[CoversClass(FaultGuard::class)]
final class KernelBootTest extends TestCase
{
    private const string CORE = 'charta/test-core';
    private const string SECRET = 'SECRET-VALUE-IN-MESSAGE';

    private Sandbox $sandbox;
    private JsonFileComponentStateStore $store;
    private ComponentLifecycle $lifecycle;
    private FixedClock $clock;
    private RegistrySet $registries;
    private ContainerBuilder $services;

    /** @var list<string> */
    private array $trace = [];

    /** @var array<string, ModuleInterface> */
    private array $modules = [];

    /** @var array<string, string> */
    private array $coreManifests = [];

    /** @var list<string> */
    private array $moduleManifests = [];

    protected function setUp(): void
    {
        $this->sandbox = new Sandbox();
        $this->store = new JsonFileComponentStateStore($this->sandbox->stateDir());
        $this->clock = new FixedClock();
        $this->lifecycle = new ComponentLifecycle($this->store, $this->clock, [self::CORE]);
        $this->registries = new RegistrySet();
        $this->registries->define('routes');
        $this->services = new ContainerBuilder();
        $this->coreManifests = [self::CORE => $this->sandbox->manifest(self::CORE)];
        $this->modules[self::CORE] = $this->tracing(self::CORE);
    }

    protected function tearDown(): void
    {
        $this->sandbox->remove();
    }

    /**
     * Module that records its phases and registers one service and one route.
     */
    private function tracing(string $id, ?\Closure $extraRegister = null, ?\Closure $onBoot = null): ModuleInterface
    {
        return new ClosureModule(
            function (ModuleRegistration $r) use ($id, $extraRegister): void {
                $this->trace[] = 'register:' . $id;
                $r->singleton('svc.' . $id, static fn(ServiceResolver $c): object => new \stdClass());
                $r->contribute('routes', 'main', $id);
                if ($extraRegister !== null) {
                    $extraRegister($r);
                }
            },
            function (ModuleContext $c) use ($id, $onBoot): void {
                $this->trace[] = 'boot:' . $id;
                if ($onBoot !== null) {
                    $onBoot($c);
                }
            },
        );
    }

    /**
     * @param array<string, string> $requires
     */
    private function addModule(string $id, array $requires = [], ?ModuleInterface $module = null, ?ComponentState $state = ComponentState::Enabled): void
    {
        $this->moduleManifests[] = $this->sandbox->manifest($id, $requires);
        $this->modules[$id] = $module ?? $this->tracing($id);
        if ($state !== null) {
            $this->lifecycle->discover($id);
            $this->lifecycle->validate($id);
            if ($state !== ComponentState::Validated) {
                $this->lifecycle->install($id);
                $this->lifecycle->enable($id);
                if ($state === ComponentState::Disabled) {
                    $this->lifecycle->disable($id);
                }
            }
        }
    }

    private function kernel(int $ttl = 60, ?\Closure $factory = null): Kernel
    {
        return new Kernel(
            $this->coreManifests,
            $this->moduleManifests,
            $this->store,
            $this->sandbox->stateDir(),
            $this->services,
            $this->registries,
            $this->clock,
            $ttl,
            '0.1.0',
            $factory ?? fn(Manifest $m): ModuleInterface => $this->modules[$m->id->value],
        );
    }

    private function state(string $id): ?ComponentState
    {
        return $this->store->get($id)?->state;
    }

    /**
     * @return list<string>
     */
    private function markerFiles(): array
    {
        return Sandbox::entries($this->sandbox->stateDir() . '/boot');
    }

    #[Test]
    public function happyPathBootsCoreFirstThenDependenciesFirst(): void
    {
        $this->addModule('acme/b', ['acme/a' => '^0.1']);
        $this->addModule('acme/a');

        $booted = $this->kernel()->boot();

        self::assertSame([
            'register:charta/test-core', 'register:acme/a', 'register:acme/b',
            'boot:charta/test-core', 'boot:acme/a', 'boot:acme/b',
        ], $this->trace);
        self::assertSame([self::CORE, 'acme/a', 'acme/b'], $booted->report->idsWith(ComponentOutcome::Loaded));
        self::assertTrue($booted->report->components[self::CORE]->core);
        self::assertSame(ComponentState::Enabled, $booted->report->components['acme/a']->state);
        self::assertTrue($booted->container()->has('svc.acme/b'));
        self::assertSame(
            ['charta/test-core:main' => self::CORE, 'acme/a:main' => 'acme/a', 'acme/b:main' => 'acme/b'],
            $booted->registries()->entries('routes'),
        );
        self::assertTrue($booted->registries()->isFrozen());
        self::assertSame([], $this->markerFiles(), 'Markers are deleted after the attempts.');
    }

    #[Test]
    public function newModulesAreRecordedButNotLoaded(): void
    {
        $this->addModule('acme/new', [], null, null);

        $booted = $this->kernel()->boot();

        self::assertSame(ComponentState::Validated, $this->state('acme/new'));
        self::assertSame(ComponentOutcome::Inactive, $booted->report->components['acme/new']->outcome);
        self::assertNotContains('register:acme/new', $this->trace);
        self::assertFalse($booted->container()->has('svc.acme/new'));
    }

    #[Test]
    public function validatedInstalledAndDisabledModulesAreNotLoaded(): void
    {
        $this->addModule('acme/validated', [], null, ComponentState::Validated);
        $this->addModule('acme/disabled', [], null, ComponentState::Disabled);
        $this->addModule('acme/installed', [], null, ComponentState::Enabled);
        $this->lifecycle->disable('acme/installed');
        $this->lifecycle->uninstall('acme/installed');
        $this->lifecycle->install('acme/installed');

        $booted = $this->kernel()->boot();

        self::assertSame(['acme/disabled', 'acme/installed', 'acme/validated'], $this->sorted($booted->report->idsWith(ComponentOutcome::Inactive)));
        self::assertSame([self::CORE], $booted->report->idsWith(ComponentOutcome::Loaded));
        self::assertSame(ComponentState::Disabled, $this->state('acme/disabled'));
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    #[Test]
    public function dependentOfADisabledModuleIsSuspendedWithoutStateChange(): void
    {
        $this->addModule('acme/base', [], null, ComponentState::Disabled);
        $this->addModule('acme/child', ['acme/base' => '^0.1']);

        $booted = $this->kernel()->boot();

        self::assertSame(ComponentOutcome::Suspended, $booted->report->components['acme/child']->outcome);
        self::assertSame('kernel.module.dependency_unavailable', $booted->report->components['acme/child']->code);
        self::assertSame(ComponentState::Enabled, $this->state('acme/child'));
    }

    #[Test]
    public function registerThrowQuarantinesTheModuleWithoutLeakingTheMessage(): void
    {
        $this->addModule('acme/bad', [], $this->tracing('acme/bad', static function (): void {
            throw new \RuntimeException(self::SECRET);
        }));
        $this->addModule('acme/child', ['acme/bad' => '^0.1']);
        $this->addModule('acme/good');

        $booted = $this->kernel()->boot();

        self::assertSame(ComponentState::Failed, $this->state('acme/bad'));
        self::assertSame('kernel.lifecycle.register_failed', $this->store->get('acme/bad')?->reasonCode);
        self::assertSame(ComponentOutcome::Failed, $booted->report->components['acme/bad']->outcome);
        self::assertSame(ComponentOutcome::Suspended, $booted->report->components['acme/child']->outcome);
        self::assertSame('kernel.lifecycle.dependency_suspended', $booted->report->components['acme/child']->code);
        self::assertSame(ComponentState::Enabled, $this->state('acme/child'));
        self::assertSame([self::CORE, 'acme/good'], $booted->report->idsWith(ComponentOutcome::Loaded));
        self::assertFalse($booted->container()->has('svc.acme/bad'), 'The buffer is discarded.');
        self::assertArrayNotHasKey('acme/bad:main', $booted->registries()->entries('routes'));
        self::assertNotContains('boot:acme/bad', $this->trace);
        self::assertNotContains('register:acme/child', $this->trace);
        self::assertSame([], $this->markerFiles(), 'The marker is deleted after a caught Throwable.');

        $dump = serialize($booted->report) . (string) file_get_contents($this->sandbox->stateDir() . '/components.json');
        self::assertStringNotContainsString(self::SECRET, $dump);
    }

    #[Test]
    public function registryCollisionAndUnknownRegistryFailTheModuleAtomically(): void
    {
        $this->addModule('acme/dup', [], $this->tracing('acme/dup', static function (ModuleRegistration $r): void {
            $r->contribute('routes', 'main', 'second');
        }));
        $this->addModule('acme/unknown', [], $this->tracing('acme/unknown', static function (ModuleRegistration $r): void {
            $r->contribute('nope', 'x', 1);
        }));

        $booted = $this->kernel()->boot();

        self::assertSame([self::CORE], $booted->report->idsWith(ComponentOutcome::Loaded));
        self::assertSame(ComponentState::Failed, $this->state('acme/dup'));
        self::assertSame(ComponentState::Failed, $this->state('acme/unknown'));
        self::assertFalse($booted->container()->has('svc.acme/dup'));
        self::assertSame(['charta/test-core:main' => self::CORE], $booted->registries()->entries('routes'));
    }

    #[Test]
    public function serviceIdCollisionWithAnotherModuleFailsOnlyTheLaterModule(): void
    {
        $this->addModule('acme/a');
        $this->addModule('acme/b', [], $this->tracing('acme/b', static function (ModuleRegistration $r): void {
            $r->singleton('svc.acme/a', static fn(ServiceResolver $c): object => new \stdClass());
        }));

        $booted = $this->kernel()->boot();

        self::assertSame(ComponentState::Enabled, $this->state('acme/a'));
        self::assertSame(ComponentState::Failed, $this->state('acme/b'));
        self::assertSame('acme/a', $booted->container()->ownerOf('svc.acme/a'));
        self::assertArrayNotHasKey('acme/b:main', $booted->registries()->entries('routes'));
    }

    #[Test]
    public function bootThrowDeactivatesTheModuleAndSuspendsItsDependents(): void
    {
        $this->addModule('acme/bad', [], $this->tracing('acme/bad', null, static function (): void {
            throw new \RuntimeException(self::SECRET);
        }));
        $this->addModule('acme/child', ['acme/bad' => '^0.1']);
        $this->addModule('acme/good');

        $booted = $this->kernel()->boot();

        self::assertSame(ComponentState::Failed, $this->state('acme/bad'));
        self::assertSame('kernel.lifecycle.boot_failed', $this->store->get('acme/bad')?->reasonCode);
        self::assertFalse($booted->container()->has('svc.acme/bad'));
        self::assertFalse($booted->container()->has('svc.acme/child'), 'A suspended dependent is deactivated too.');
        self::assertSame(
            ['charta/test-core:main' => self::CORE, 'acme/good:main' => 'acme/good'],
            $booted->registries()->entries('routes'),
        );
        self::assertSame(ComponentOutcome::Suspended, $booted->report->components['acme/child']->outcome);
        self::assertNotContains('boot:acme/child', $this->trace);
        self::assertContains('boot:acme/good', $this->trace);
        self::assertStringNotContainsString(self::SECRET, serialize($booted->report));
    }

    #[Test]
    public function coreRegisterThrowStopsTheBootAndKeepsThePreviousThrowable(): void
    {
        $this->modules[self::CORE] = $this->tracing(self::CORE, static function (): void {
            throw new \RuntimeException(self::SECRET);
        });
        $this->addModule('acme/a');

        try {
            $this->kernel()->boot();
            self::fail('Expected KernelBootFailed.');
        } catch (KernelBootFailed $e) {
            self::assertSame(LifecycleErrorCode::CoreFailed, $e->errorCode());
            self::assertSame(self::CORE, $e->componentId);
            self::assertSame('register', $e->phase);
            self::assertStringNotContainsString(self::SECRET, $e->getMessage());
            self::assertInstanceOf(\RuntimeException::class, $e->getPrevious());
        }
        self::assertNotContains('register:acme/a', $this->trace);
    }

    #[Test]
    public function coreBootThrowStopsTheBoot(): void
    {
        $this->modules[self::CORE] = $this->tracing(self::CORE, null, static function (): void {
            throw new \LogicException(self::SECRET);
        });
        $this->addModule('acme/a');

        try {
            $this->kernel()->boot();
            self::fail('Expected KernelBootFailed.');
        } catch (KernelBootFailed $e) {
            self::assertSame('boot', $e->phase);
        }
        self::assertNotContains('boot:acme/a', $this->trace);
    }

    #[Test]
    public function coreRegistryCollisionStopsTheBoot(): void
    {
        $this->modules[self::CORE] = $this->tracing(self::CORE, static function (ModuleRegistration $r): void {
            $r->contribute('routes', 'main', 'twice');
        });

        $this->expectException(KernelBootFailed::class);
        $this->kernel()->boot();
    }

    #[Test]
    public function invalidCoreManifestOrIdMismatchStopsTheBoot(): void
    {
        $this->coreManifests = [self::CORE => $this->sandbox->raw('core.json', '{"manifest":1}')];
        try {
            $this->kernel()->boot();
            self::fail('Expected KernelBootFailed.');
        } catch (KernelBootFailed $e) {
            self::assertSame('manifest', $e->phase);
        }

        $this->coreManifests = [self::CORE => $this->sandbox->manifest('charta/other')];
        $this->expectException(KernelBootFailed::class);
        $this->kernel()->boot();
    }

    #[Test]
    public function coreRecordInTheStoreIsIgnored(): void
    {
        $this->store->save(new \ChartaVacua\Kernel\Lifecycle\ComponentRecord(self::CORE, ComponentState::Disabled, null, $this->clock->now()));

        $booted = $this->kernel()->boot();

        self::assertSame([self::CORE], $booted->report->idsWith(ComponentOutcome::Loaded));
    }

    #[Test]
    public function versionMismatchOfAnEnabledModuleSetsIncompatibleAndSuspendsDependents(): void
    {
        $this->addModule('acme/old', [DependencyKernelId::ID => '^9.0']);
        $this->addModule('acme/child', ['acme/old' => '^0.1']);

        $booted = $this->kernel()->boot();

        self::assertSame(ComponentState::Incompatible, $this->state('acme/old'));
        self::assertSame('kernel.module.incompatible', $this->store->get('acme/old')?->reasonCode);
        self::assertSame(ComponentOutcome::Incompatible, $booted->report->components['acme/old']->outcome);
        self::assertSame(ComponentOutcome::Suspended, $booted->report->components['acme/child']->outcome);
        self::assertSame(ComponentState::Enabled, $this->state('acme/child'));
        self::assertNotContains('register:acme/old', $this->trace);

        // The next boot treats it as unavailable and does not touch the state again.
        $second = $this->rebuild()->boot();
        self::assertSame(ComponentOutcome::Inactive, $second->report->components['acme/old']->outcome);
    }

    private function rebuild(): Kernel
    {
        $this->services = new ContainerBuilder();
        $this->registries = new RegistrySet();
        $this->registries->define('routes');

        return $this->kernel();
    }

    #[Test]
    public function invalidNonCoreManifestIsRejectedAndRecoversWhenFixed(): void
    {
        $path = $this->sandbox->raw('m-bad.json', '{"manifest":1,"id":"acme/bad","version":"nope","kind":"module","entrypoint":"A\\\\B"}');
        $unreadable = $this->sandbox->raw('m-broken.json', '{not json');
        $this->moduleManifests = [$path, $unreadable];

        $booted = $this->kernel()->boot();

        self::assertSame(ComponentState::Rejected, $this->state('acme/bad'));
        self::assertSame('kernel.manifest.invalid', $this->store->get('acme/bad')?->reasonCode);
        self::assertSame(ComponentOutcome::Rejected, $booted->report->components['acme/bad']->outcome);
        self::assertSame(ComponentOutcome::Rejected, $booted->report->components['manifest#1']->outcome);
        self::assertSame([self::CORE], $booted->report->idsWith(ComponentOutcome::Loaded));

        // Package replaced: Rejected -> Discovered -> Validated.
        $this->modules['acme/bad'] = $this->tracing('acme/bad');
        $this->moduleManifests = [$this->sandbox->manifest('acme/bad')];
        $this->rebuild()->boot();
        self::assertSame(ComponentState::Validated, $this->state('acme/bad'));
    }

    #[Test]
    public function enabledModuleWithABrokenManifestBecomesFailed(): void
    {
        $this->addModule('acme/a');
        $this->moduleManifests = [$this->sandbox->raw('m-a.json', '{"manifest":1,"id":"acme/a"}')];

        $booted = $this->kernel()->boot();

        self::assertSame(ComponentState::Failed, $this->state('acme/a'));
        self::assertSame(ComponentOutcome::Rejected, $booted->report->components['acme/a']->outcome);
        self::assertNotContains('register:acme/a', $this->trace);
    }

    #[Test]
    public function nonCoreManifestCannotTakeACoreIdOrTheCoreVendor(): void
    {
        $this->moduleManifests = [
            $this->sandbox->manifest(self::CORE),
            $this->sandbox->manifest('charta/sneaky'),
        ];

        $booted = $this->kernel()->boot();

        self::assertSame(ComponentState::Rejected, $this->state('charta/sneaky'));
        self::assertSame(2, count($booted->report->idsWith(ComponentOutcome::Rejected)));
        self::assertNull($this->store->get(self::CORE), 'The core state is untouched.');
        self::assertSame([self::CORE], $booted->report->idsWith(ComponentOutcome::Loaded));
    }

    #[Test]
    public function corruptStateStopsTheBootWithoutResettingIt(): void
    {
        mkdir($this->sandbox->stateDir(), 0700, true);
        file_put_contents($this->sandbox->stateDir() . '/components.json', '{broken');

        try {
            $this->kernel()->boot();
            self::fail('Expected StateException.');
        } catch (StateException $e) {
            self::assertSame(StateErrorCode::Corrupt, $e->errorCode());
        }
        self::assertSame('{broken', file_get_contents($this->sandbox->stateDir() . '/components.json'));
        self::assertSame([], $this->trace);
    }

    #[Test]
    public function unwritableMarkerDirectoryStopsTheBoot(): void
    {
        $this->addModule('acme/a');
        file_put_contents($this->sandbox->stateDir() . '/boot', 'not a directory');

        $this->expectException(StateException::class);
        $this->kernel()->boot();
    }

    #[Test]
    public function defaultFactoryRejectsAClassThatIsNotAModule(): void
    {
        $this->addModule('acme/a');

        $default = (new \ReflectionMethod(Kernel::class, 'defaultFactory'))->getClosure(null);
        $factory = function (Manifest $m) use ($default): ModuleInterface {
            $module = $m->id->value === self::CORE ? $this->modules[self::CORE] : $default($m);
            self::assertInstanceOf(ModuleInterface::class, $module);

            return $module;
        };
        $booted = $this->kernel(60, $factory)->boot();

        self::assertSame(ComponentState::Failed, $this->state('acme/a'));
        self::assertSame('kernel.lifecycle.register_failed', $booted->report->components['acme/a']->code);
    }

    #[Test]
    public function aKernelBootsOnlyOnce(): void
    {
        $kernel = $this->kernel();
        $kernel->boot();

        $this->expectException(\LogicException::class);
        $kernel->boot();
    }

    #[Test]
    public function resetRequestScopeDropsRequestInstances(): void
    {
        $this->addModule('acme/a', [], $this->tracing('acme/a', static function (ModuleRegistration $r): void {
            $r->requestScoped('req', static fn(ServiceResolver $c): object => new \stdClass());
        }));

        $booted = $this->kernel()->boot();
        $first = $booted->container()->get('req');
        self::assertSame($first, $booted->container()->get('req'));
        $booted->resetRequestScope();

        self::assertNotSame($first, $booted->container()->get('req'));
    }

    #[Test]
    public function moduleSeesOnlyVisibleServicesWhileBooting(): void
    {
        $seen = [];
        $this->addModule('acme/a');
        $this->addModule('acme/b', ['acme/a' => '^0.1'], $this->tracing('acme/b', null, function (ModuleContext $c) use (&$seen): void {
            $seen[] = $c->service('svc.acme/a')::class;
            try {
                $c->service('svc.acme/c');
            } catch (\Throwable $e) {
                $seen[] = $e::class;
            }
        }));
        $this->addModule('acme/c', ['acme/a' => '^0.1']);

        $this->kernel()->boot();

        self::assertSame([\stdClass::class, \ChartaVacua\Kernel\Module\ModuleException::class], $seen);
    }

    #[Test]
    public function staleMarkerQuarantinesItsComponentAndFreshMarkerIsLeftAlone(): void
    {
        $this->addModule('acme/stale');
        $this->addModule('acme/fresh');
        $markers = new BootMarkers($this->sandbox->stateDir(), $this->clock, 60);
        $stale = $markers->create('acme/stale', BootPhase::Boot);
        $this->clock->advance(120);
        $fresh = $markers->create('acme/fresh', BootPhase::Register);
        $coreMarker = $markers->create(self::CORE, BootPhase::Boot);
        $this->clock->advance(-120);
        // Re-age: "stale" was written at t0 and the clock is at t0+0; move forward 90 s.
        $this->clock->advance(90);
        file_put_contents($coreMarker, (string) json_encode(['component' => self::CORE, 'phase' => 'boot', 'startedAt' => '2020-01-01T00:00:00+00:00']));

        $booted = $this->kernel()->boot();

        self::assertSame(ComponentState::Failed, $this->state('acme/stale'));
        self::assertSame('kernel.lifecycle.stale_marker', $this->store->get('acme/stale')?->reasonCode);
        self::assertFileDoesNotExist($stale);
        self::assertFileExists($fresh);
        self::assertFileDoesNotExist($coreMarker);
        self::assertSame(ComponentState::Enabled, $this->state('acme/fresh'));
        self::assertSame([self::CORE, 'acme/fresh'], $booted->report->idsWith(ComponentOutcome::Loaded));
        self::assertSame(ComponentOutcome::Inactive, $booted->report->components['acme/stale']->outcome);
        self::assertSame([basename($fresh)], $this->markerFiles());
    }

    #[Test]
    public function staleMarkerOfAnAlreadyFailedComponentIsJustDeleted(): void
    {
        $this->addModule('acme/a');
        $this->lifecycle->markFailed('acme/a', LifecycleErrorCode::FatalError);
        $markers = new BootMarkers($this->sandbox->stateDir(), $this->clock, 60);
        $path = $markers->create('acme/a', BootPhase::Register);
        $this->clock->advance(61);

        $this->kernel()->boot();

        self::assertFileDoesNotExist($path);
        self::assertSame('kernel.lifecycle.fatal_error', $this->store->get('acme/a')?->reasonCode);
    }

    #[Test]
    public function unparsableMarkersAreJudgedByFileTime(): void
    {
        mkdir($this->sandbox->stateDir() . '/boot', 0700, true);
        $old = $this->sandbox->stateDir() . '/boot/aaaaaaaaaaaaaaaa.json';
        $new = $this->sandbox->stateDir() . '/boot/bbbbbbbbbbbbbbbb.json';
        $other = $this->sandbox->stateDir() . '/boot/notes.txt';
        file_put_contents($old, '{garbage');
        file_put_contents($new, '{garbage');
        file_put_contents($other, 'x');
        touch($old, $this->clock->now()->getTimestamp() - 3600);
        touch($new, $this->clock->now()->getTimestamp());

        $this->kernel()->boot();

        self::assertFileDoesNotExist($old);
        self::assertFileExists($new);
        self::assertFileExists($other);
    }
}

/**
 * Names the kernel pseudo-module used in `requires` (avoids a magic string in tests).
 */
final class DependencyKernelId
{
    public const string ID = \ChartaVacua\Kernel\Module\DependencyResolver::KERNEL_ID;
}
