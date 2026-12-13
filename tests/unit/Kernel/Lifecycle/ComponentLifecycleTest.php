<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Kernel\Lifecycle;

use ChartaVacua\Kernel\Lifecycle\ComponentLifecycle;
use ChartaVacua\Kernel\Lifecycle\ComponentRecord;
use ChartaVacua\Kernel\Lifecycle\ComponentState;
use ChartaVacua\Kernel\Lifecycle\ComponentStateStore;
use ChartaVacua\Kernel\Lifecycle\JsonFileComponentStateStore;
use ChartaVacua\Kernel\Lifecycle\LifecycleErrorCode;
use ChartaVacua\Kernel\Lifecycle\LifecycleException;
use ChartaVacua\Kernel\Lifecycle\StateErrorCode;
use ChartaVacua\Kernel\Lifecycle\StateException;
use ChartaVacua\Kernel\Module\ManifestErrorCode;
use ChartaVacua\Tests\Fixtures\Kernel\FixedClock;
use ChartaVacua\Tests\Fixtures\Kernel\Sandbox;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../fixtures/kernel/Support.php';

#[CoversClass(ComponentLifecycle::class)]
#[CoversClass(LifecycleException::class)]
final class ComponentLifecycleTest extends TestCase
{
    private Sandbox $sandbox;
    private JsonFileComponentStateStore $store;
    private ComponentLifecycle $lifecycle;

    protected function setUp(): void
    {
        $this->sandbox = new Sandbox();
        $this->store = new JsonFileComponentStateStore($this->sandbox->stateDir());
        $this->lifecycle = new ComponentLifecycle($this->store, new FixedClock(), ['charta/core-x']);
    }

    protected function tearDown(): void
    {
        $this->sandbox->remove();
    }

    private function state(string $id): ?ComponentState
    {
        return $this->store->get($id)?->state;
    }

    #[Test]
    public function fullRoundTripThroughTheDiagram(): void
    {
        $l = $this->lifecycle;
        $l->discover('acme/a');
        $l->validate('acme/a');
        $l->install('acme/a');
        $l->enable('acme/a');
        $l->disable('acme/a');
        $l->enable('acme/a');
        $l->markIncompatible('acme/a', ManifestErrorCode::Invalid);
        self::assertSame('kernel.manifest.invalid', $this->store->get('acme/a')?->reasonCode);
        $l->disable('acme/a');
        $l->uninstall('acme/a');
        $l->install('acme/a');
        $l->enable('acme/a');
        $l->markFailed('acme/a', LifecycleErrorCode::BootFailed);
        self::assertSame(ComponentState::Failed, $this->state('acme/a'));
        $l->enable('acme/a');
        self::assertSame(ComponentState::Enabled, $this->state('acme/a'));
        self::assertNull($this->store->get('acme/a')?->reasonCode);
    }

    #[Test]
    public function rejectedComponentCanBeDiscoveredAgain(): void
    {
        $this->lifecycle->discover('acme/a');
        $this->lifecycle->reject('acme/a', ManifestErrorCode::Invalid);
        $this->lifecycle->discover('acme/a');
        // discover() on an existing record is a transition Rejected -> Discovered.
        self::assertSame(ComponentState::Discovered, $this->state('acme/a'));
    }

    #[Test]
    public function invalidTransitionIsRefusedAndStateIsKept(): void
    {
        $this->lifecycle->discover('acme/a');

        try {
            $this->lifecycle->enable('acme/a');
            self::fail('Expected LifecycleException.');
        } catch (LifecycleException $e) {
            self::assertSame(LifecycleErrorCode::InvalidTransition, $e->errorCode());
            self::assertSame('discovered', $e->context()['from']);
            self::assertSame('enabled', $e->context()['to']);
        }
        self::assertSame(ComponentState::Discovered, $this->state('acme/a'));
    }

    #[Test]
    public function unknownComponentIsRefused(): void
    {
        try {
            $this->lifecycle->enable('acme/missing');
            self::fail('Expected LifecycleException.');
        } catch (LifecycleException $e) {
            self::assertSame(LifecycleErrorCode::UnknownComponent, $e->errorCode());
        }
        self::assertNull($this->store->get('acme/missing'));
    }

    #[Test]
    public function coreComponentsAreImmutable(): void
    {
        $operations = [
            fn() => $this->lifecycle->discover('charta/core-x'),
            fn() => $this->lifecycle->validate('charta/core-x'),
            fn() => $this->lifecycle->install('charta/core-x'),
            fn() => $this->lifecycle->enable('charta/core-x'),
            fn() => $this->lifecycle->disable('charta/core-x'),
            fn() => $this->lifecycle->uninstall('charta/core-x'),
        ];
        foreach ($operations as $operation) {
            try {
                $operation();
                self::fail('Expected LifecycleException.');
            } catch (LifecycleException $e) {
                self::assertSame(LifecycleErrorCode::CoreImmutable, $e->errorCode());
            }
        }
        $this->expectException(LifecycleException::class);
        $this->lifecycle->markFailed('charta/core-x', LifecycleErrorCode::BootFailed);
    }

    #[Test]
    public function canTransitionReflectsTheStore(): void
    {
        self::assertTrue($this->lifecycle->canTransition('acme/a', ComponentState::Discovered));
        self::assertFalse($this->lifecycle->canTransition('acme/a', ComponentState::Failed));
        self::assertFalse($this->lifecycle->canTransition('charta/core-x', ComponentState::Discovered));
        $this->lifecycle->discover('acme/a');
        self::assertTrue($this->lifecycle->canTransition('acme/a', ComponentState::Validated));
    }

    #[Test]
    public function interleavedWritersConflictAndTheFirstWriteIsKept(): void
    {
        $other = new ComponentLifecycle(new JsonFileComponentStateStore($this->sandbox->stateDir()), new FixedClock(), []);
        $this->lifecycle->discover('acme/a');
        $this->lifecycle->validate('acme/a');
        $this->lifecycle->install('acme/a');

        // A reads "installed"; B enables and disables in the meantime; A then writes from the stale read.
        $stale = new class ($this->store) implements ComponentStateStore {
            public ?\Closure $beforeSave = null;

            public function __construct(private readonly ComponentStateStore $inner) {}

            public function all(): array
            {
                return $this->inner->all();
            }

            public function get(string $id): ?ComponentRecord
            {
                return $this->inner->get($id);
            }

            public function save(ComponentRecord $record): void
            {
                $this->inner->save($record);
            }

            public function compareAndSave(ComponentRecord $record, ?ComponentState $expected): void
            {
                if ($this->beforeSave !== null) {
                    ($this->beforeSave)();
                }
                $this->inner->compareAndSave($record, $expected);
            }
        };
        $stale->beforeSave = static fn() => $other->enable('acme/a');
        $a = new ComponentLifecycle($stale, new FixedClock(), []);

        try {
            $a->uninstall('acme/a');
            self::fail('Expected a conflict.');
        } catch (StateException $e) {
            self::assertSame(StateErrorCode::Conflict, $e->errorCode());
        }
        self::assertSame(ComponentState::Enabled, $this->state('acme/a'));
    }

    #[Test]
    public function compareAndSaveChecksTheExpectedState(): void
    {
        $record = static fn(ComponentState $s): ComponentRecord => new ComponentRecord('acme/a', $s, null, new FixedClock()->now());

        $this->store->compareAndSave($record(ComponentState::Discovered), null);
        $this->store->compareAndSave($record(ComponentState::Validated), ComponentState::Discovered);
        self::assertSame(ComponentState::Validated, $this->state('acme/a'));

        foreach ([null, ComponentState::Discovered] as $wrong) {
            try {
                $this->store->compareAndSave($record(ComponentState::Installed), $wrong);
                self::fail('Expected a conflict.');
            } catch (StateException $e) {
                self::assertSame('kernel.state.conflict', $e->errorCode()->value);
            }
        }
        self::assertSame(ComponentState::Validated, $this->state('acme/a'));
    }
}
