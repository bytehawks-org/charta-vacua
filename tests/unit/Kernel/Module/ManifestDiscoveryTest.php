<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Kernel\Module;

use ChartaVacua\Kernel\Lifecycle\ComponentLifecycle;
use ChartaVacua\Kernel\Lifecycle\ComponentState;
use ChartaVacua\Kernel\Lifecycle\JsonFileComponentStateStore;
use ChartaVacua\Kernel\Module\ManifestDiscovery;
use ChartaVacua\Tests\Fixtures\Kernel\FixedClock;
use ChartaVacua\Tests\Fixtures\Kernel\Sandbox;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../fixtures/kernel/Support.php';

#[CoversClass(ManifestDiscovery::class)]
final class ManifestDiscoveryTest extends TestCase
{
    private Sandbox $sandbox;
    private JsonFileComponentStateStore $store;
    private ManifestDiscovery $discovery;

    protected function setUp(): void
    {
        $this->sandbox = new Sandbox();
        $this->store = new JsonFileComponentStateStore($this->sandbox->stateDir());
        $clock = new FixedClock();
        $this->discovery = new ManifestDiscovery($this->store, new ComponentLifecycle($this->store, $clock, ['charta/core']), $clock, ['charta/core']);
    }

    protected function tearDown(): void
    {
        $this->sandbox->remove();
    }

    #[Test]
    public function newValidManifestBecomesValidated(): void
    {
        $manifests = $this->discovery->discover([$this->sandbox->manifest('acme/one')]);

        self::assertSame(['acme/one'], array_map(static fn($m): string => $m->id->value, $manifests));
        self::assertSame(ComponentState::Validated, $this->store->get('acme/one')?->state);
    }

    #[Test]
    public function aKnownStateIsKept(): void
    {
        $path = $this->sandbox->manifest('acme/one');
        $this->discovery->discover([$path]);
        $lifecycle = new ComponentLifecycle($this->store, new FixedClock(), ['charta/core']);
        $lifecycle->install('acme/one');
        $lifecycle->enable('acme/one');

        $this->discovery->discover([$path]);

        self::assertSame(ComponentState::Enabled, $this->store->get('acme/one')?->state);
    }

    #[Test]
    public function unparsableManifestWithReadableIdIsRejected(): void
    {
        $path = $this->sandbox->raw('bad.json', '{"manifest":1,"id":"acme/bad","version":"nope","kind":"module","entrypoint":"X","requires":{}}');

        $manifests = $this->discovery->discover([$path]);

        self::assertSame([], $manifests);
        self::assertSame(ComponentState::Rejected, $this->store->get('acme/bad')?->state);
    }

    #[Test]
    public function aRejectedManifestThatBecomesValidIsValidatedAgain(): void
    {
        $bad = $this->sandbox->raw('m.json', '{"manifest":1,"id":"acme/fix","version":"nope","kind":"module","entrypoint":"X","requires":{}}');
        $this->discovery->discover([$bad]);
        $good = $this->sandbox->raw('m.json', '{"manifest":1,"id":"acme/fix","version":"1.0.0","kind":"module","entrypoint":"X","requires":{}}');

        $this->discovery->discover([$good]);

        self::assertSame(ComponentState::Validated, $this->store->get('acme/fix')?->state);
    }

    #[Test]
    public function aCoreIdClaimLeavesNoRecordAndIsNotReturned(): void
    {
        $manifests = $this->discovery->discover([$this->sandbox->manifest('charta/core')]);

        self::assertSame([], $manifests);
        self::assertNull($this->store->get('charta/core'));
    }

    #[Test]
    public function aMissingFileIsIgnored(): void
    {
        self::assertSame([], $this->discovery->discover([$this->sandbox->dir . '/none.json']));
    }
}
