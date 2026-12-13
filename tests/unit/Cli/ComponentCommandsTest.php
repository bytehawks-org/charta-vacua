<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Cli;

use ChartaVacua\Tests\Fixtures\Cli\CliTestCase;
use ChartaVacua\Cli\Application;
use ChartaVacua\Cli\Component\ComponentListCommand;
use ChartaVacua\Cli\Component\ComponentTransitionCommand;
use ChartaVacua\Kernel\Lifecycle\ComponentLifecycle;
use ChartaVacua\Kernel\Lifecycle\ComponentRecord;
use ChartaVacua\Kernel\Lifecycle\ComponentState;
use ChartaVacua\Kernel\Lifecycle\ComponentStateStore;
use ChartaVacua\Kernel\Lifecycle\JsonFileComponentStateStore;
use ChartaVacua\Kernel\Module\Manifest;
use ChartaVacua\Kernel\Module\ModuleId;
use ChartaVacua\Kernel\Module\ModuleKind;
use ChartaVacua\Tests\Fixtures\Kernel\FixedClock;
use ChartaVacua\Tests\Fixtures\Kernel\Sandbox;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__ . '/../../fixtures/kernel/Support.php';

require_once __DIR__ . '/../../fixtures/cli/CliTestCase.php';

#[CoversClass(ComponentListCommand::class)]
#[CoversClass(ComponentTransitionCommand::class)]
final class ComponentCommandsTest extends CliTestCase
{
    private Sandbox $sandbox;
    private JsonFileComponentStateStore $store;
    private Application $app;

    protected function setUp(): void
    {
        $this->sandbox = new Sandbox();
        $this->store = new JsonFileComponentStateStore($this->sandbox->stateDir());
        $this->app = $this->application($this->store);
    }

    protected function tearDown(): void
    {
        $this->sandbox->remove();
    }

    private function application(ComponentStateStore $store): Application
    {
        $lifecycle = new ComponentLifecycle($store, new FixedClock(), ['charta/core-x']);
        $manifest = new Manifest(new ModuleId('acme/undiscovered'), '1.0.0', ModuleKind::Module, 'Acme\\Entry');

        return new Application([
            new ComponentListCommand($store, [$manifest], ['charta/core-x']),
            ComponentTransitionCommand::install($lifecycle),
            ComponentTransitionCommand::enable($lifecycle),
            ComponentTransitionCommand::disable($lifecycle),
        ]);
    }

    private function seed(string $id, ComponentState $state, ?string $reason = null): void
    {
        $this->store->save(new ComponentRecord($id, $state, $reason, new \DateTimeImmutable('2026-12-13T10:00:00+00:00')));
    }

    #[Test]
    public function listShowsCoreStoredAndUndiscoveredComponents(): void
    {
        $this->seed('acme/a', ComponentState::Failed, 'kernel.lifecycle.boot_failed');
        $this->seed('acme/b', ComponentState::Enabled);

        self::assertSame(0, $this->app->run(['component:list'], $this->makeOutput()));
        self::assertSame(
            "ID\tSTATE\tREASON\n"
            . "acme/a\tfailed\tkernel.lifecycle.boot_failed\n"
            . "acme/b\tenabled\t-\n"
            . "acme/undiscovered\t-\t-\n"
            . "charta/core-x\tcore\t-\n",
            $this->stdout(),
        );
    }

    #[Test]
    public function listCanFilterByStateAndRejectsAnUnknownState(): void
    {
        $this->seed('acme/a', ComponentState::Failed);
        $this->seed('acme/b', ComponentState::Enabled);

        self::assertSame(0, $this->app->run(['component:list', '--state=failed'], $this->makeOutput()));
        self::assertStringContainsString('acme/a', $this->stdout());
        self::assertStringNotContainsString('acme/b', $this->stdout());

        self::assertSame(0, $this->app->run(['component:list', '--state', 'uninstalled'], $this->makeOutput()));
        self::assertSame("No components found.\n", $this->stdout());

        self::assertSame(2, $this->app->run(['component:list', '--state=bogus'], $this->makeOutput()));
        self::assertStringContainsString('cli.usage.invalid_option_value', $this->stderr());
    }

    #[Test]
    public function installEnableDisableChangeTheStoredState(): void
    {
        $this->seed('acme/a', ComponentState::Validated);

        self::assertSame(0, $this->app->run(['component:install', 'acme/a'], $this->makeOutput()));
        self::assertSame("Component acme/a is now installed.\n", $this->stdout());
        self::assertSame(ComponentState::Installed, $this->store->get('acme/a')?->state);

        self::assertSame(0, $this->app->run(['component:enable', 'acme/a'], $this->makeOutput()));
        self::assertSame(ComponentState::Enabled, $this->store->get('acme/a')?->state);

        self::assertSame(0, $this->app->run(['component:disable', 'acme/a'], $this->makeOutput()));
        self::assertSame(ComponentState::Disabled, $this->store->get('acme/a')?->state);
    }

    #[Test]
    public function aFailedComponentCanBeDisabledByTheRecoveryCommand(): void
    {
        $this->seed('acme/a', ComponentState::Failed, 'kernel.lifecycle.boot_failed');

        self::assertSame(0, $this->app->run(['component:disable', 'acme/a'], $this->makeOutput()));
        self::assertSame(ComponentState::Disabled, $this->store->get('acme/a')?->state);
    }

    #[Test]
    public function outputIsLocalized(): void
    {
        $this->seed('acme/a', ComponentState::Installed);

        self::assertSame(0, $this->app->run(['component:enable', 'acme/a'], $this->makeOutput('it')));
        self::assertSame("Il componente acme/a ora è enabled.\n", $this->stdout());
    }

    #[Test]
    public function coreComponentsAreRefused(): void
    {
        self::assertSame(1, $this->app->run(['component:disable', 'charta/core-x'], $this->makeOutput()));
        self::assertStringStartsWith('kernel.lifecycle.core_immutable: ', $this->stderr());
        self::assertNull($this->store->get('charta/core-x'));
    }

    #[Test]
    public function unknownAndInvalidIdsAreRefused(): void
    {
        self::assertSame(1, $this->app->run(['component:enable', 'acme/none'], $this->makeOutput()));
        self::assertStringStartsWith('kernel.lifecycle.unknown_component: ', $this->stderr());

        self::assertSame(1, $this->app->run(["component:enable", "bad\e[0m"], $this->makeOutput()));
        self::assertStringStartsWith('kernel.lifecycle.unknown_component: ', $this->stderr());
        self::assertStringNotContainsString("\e", $this->stderr());
    }

    #[Test]
    public function aForbiddenTransitionIsRefusedAndKeepsTheState(): void
    {
        $this->seed('acme/a', ComponentState::Discovered);

        self::assertSame(1, $this->app->run(['component:enable', 'acme/a'], $this->makeOutput()));
        self::assertStringStartsWith('kernel.lifecycle.invalid_transition: ', $this->stderr());
        self::assertSame(ComponentState::Discovered, $this->store->get('acme/a')?->state);
    }

    #[Test]
    public function aCompareAndSetConflictExitsWithOneAndTheConflictCode(): void
    {
        $this->seed('acme/a', ComponentState::Installed);
        // The state changes between the read of the lifecycle and its write.
        $racing = new class ($this->store) implements ComponentStateStore {
            public function __construct(private readonly ComponentStateStore $inner) {}

            public function all(): array
            {
                return $this->inner->all();
            }

            public function get(string $id): ?ComponentRecord
            {
                $record = $this->inner->get($id);
                $this->inner->save(new ComponentRecord($id, ComponentState::Disabled, null, new \DateTimeImmutable('2026-12-13T10:00:00+00:00')));

                return $record;
            }

            public function save(ComponentRecord $record): void
            {
                $this->inner->save($record);
            }

            public function compareAndSave(ComponentRecord $record, ?ComponentState $expected): void
            {
                $this->inner->compareAndSave($record, $expected);
            }
        };

        self::assertSame(1, $this->application($racing)->run(['component:enable', 'acme/a'], $this->makeOutput()));
        self::assertSame("kernel.state.conflict: The component state changed while the operation ran.\n", $this->stderr());
        self::assertSame(ComponentState::Disabled, $this->store->get('acme/a')?->state);
    }

    #[Test]
    public function aCorruptStateFileFailsWithTheStateCode(): void
    {
        mkdir($this->sandbox->stateDir(), 0700, true);
        file_put_contents($this->sandbox->stateDir() . '/components.json', '{broken');

        self::assertSame(1, $this->app->run(['component:list'], $this->makeOutput()));
        self::assertStringStartsWith('kernel.state.corrupt: ', $this->stderr());
    }

    #[Test]
    public function usageErrorsOfTheRecoveryCommands(): void
    {
        self::assertSame(2, $this->app->run(['component:enable'], $this->makeOutput()));
        self::assertStringContainsString('cli.usage.missing_argument', $this->stderr());
    }
}
