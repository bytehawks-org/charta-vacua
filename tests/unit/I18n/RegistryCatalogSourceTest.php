<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\I18n;

use ChartaVacua\I18n\CatalogRepository;
use ChartaVacua\I18n\LocaleTag;
use ChartaVacua\I18n\MessageFormatTranslator;
use ChartaVacua\I18n\RegistryCatalogSource;
use ChartaVacua\Kernel\Bootstrap\ComponentOutcome;
use ChartaVacua\Kernel\Bootstrap\Kernel;
use ChartaVacua\Kernel\Lifecycle\ComponentLifecycle;
use ChartaVacua\Kernel\Lifecycle\JsonFileComponentStateStore;
use ChartaVacua\Kernel\Module\Manifest;
use ChartaVacua\Kernel\Module\ModuleInterface;
use ChartaVacua\Kernel\Module\ModuleRegistration;
use ChartaVacua\Kernel\Registry\RegistrySet;
use ChartaVacua\Tests\Fixtures\Kernel\ClosureModule;
use ChartaVacua\Tests\Fixtures\Kernel\FixedClock;
use ChartaVacua\Tests\Fixtures\Kernel\Sandbox;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/kernel/Support.php';

#[CoversClass(RegistryCatalogSource::class)]
final class RegistryCatalogSourceTest extends TestCase
{
    private const string CORE = 'charta/test-core';

    private Sandbox $sandbox;

    protected function setUp(): void
    {
        $this->sandbox = new Sandbox();
    }

    protected function tearDown(): void
    {
        $this->sandbox->remove();
    }

    private function catalogDir(string $name, string $message): string
    {
        $dir = $this->sandbox->dir . '/' . $name . '/locales';
        mkdir($dir, 0700, true);
        $module = str_replace('-', '_', explode('/', $name, 2)[1] ?? $name);
        file_put_contents($dir . '/en.json', json_encode(['catalog' => 1, 'locale' => 'en', 'messages' => [$module . '.ui.label.hello' => $message]], JSON_THROW_ON_ERROR));

        return $dir;
    }

    #[Test]
    public function onlyActiveModulesContributeCatalogsAndBadPathsAreRejected(): void
    {
        $store = new JsonFileComponentStateStore($this->sandbox->stateDir());
        $clock = new FixedClock();
        $lifecycle = new ComponentLifecycle($store, $clock, [self::CORE]);
        $registries = new RegistrySet();
        RegistryCatalogSource::define($registries);

        $good = $this->catalogDir('good', 'Hello from good.');
        $bad = $this->catalogDir('bad', 'Hello from bad.');
        $evil = $this->sandbox->dir . '/evil';
        mkdir($evil . '/locales', 0700, true);
        $outside = $this->catalogDir('outside', 'Hello from outside.');
        $linked = $evil . '/locales-link';
        symlink($outside, $linked);

        $contribute = static fn(string $path): \Closure => static function (ModuleRegistration $r) use ($path): void {
            $r->contribute(RegistryCatalogSource::REGISTRY, RegistryCatalogSource::KEY, $path);
        };
        $modules = [
            self::CORE => new ClosureModule(),
            'acme/good' => new ClosureModule($contribute($good)),
            // Contributes, then fails in register: the buffer is discarded.
            'acme/bad' => new ClosureModule(static function (ModuleRegistration $r) use ($bad): void {
                $r->contribute(RegistryCatalogSource::REGISTRY, RegistryCatalogSource::KEY, $bad);
                throw new \RuntimeException('boom');
            }),
            'acme/evil' => new ClosureModule($contribute($evil . '/locales/../../outside/locales')),
            'acme/link' => new ClosureModule($contribute($linked)),
        ];
        $manifests = [];
        foreach (array_keys($modules) as $id) {
            if ($id === self::CORE) {
                continue;
            }
            $manifests[] = $this->sandbox->manifest($id);
            $lifecycle->discover($id);
            $lifecycle->validate($id);
            $lifecycle->install($id);
            $lifecycle->enable($id);
        }

        $kernel = new Kernel(
            [self::CORE => $this->sandbox->manifest(self::CORE)],
            $manifests,
            $store,
            $this->sandbox->stateDir(),
            registries: $registries,
            clock: $clock,
            kernelVersion: '0.1.0',
            entrypointFactory: static fn(Manifest $m): ModuleInterface => $modules[$m->id->value],
        );
        $booted = $kernel->boot();
        self::assertSame(ComponentOutcome::Failed, $booted->report->components['acme/bad']->outcome);

        $reporter = new RecordingReporter();
        $source = new RegistryCatalogSource(
            [self::CORE => $this->sandbox->dir . '/core'],
            $booted->registries(),
            [
                'acme/good' => $this->sandbox->dir . '/good',
                'acme/bad' => $this->sandbox->dir . '/bad',
                'acme/evil' => $evil,
                'acme/link' => $evil,
            ],
            $reporter,
        );

        $directories = $source->catalogDirectories();
        self::assertSame([self::CORE, 'acme/good'], array_keys($directories));
        self::assertSame(realpath($good), $directories['acme/good']);
        sort($reporter->reports);
        self::assertSame([
            'i18n.catalog.path_outside_module acme/evil - -',
            'i18n.catalog.path_outside_module acme/link - -',
        ], $reporter->reports);

        $translator = new MessageFormatTranslator(new CatalogRepository($source), LocaleTag::fromString('en'));
        self::assertSame('Hello from good.', $translator->translate('acme/good', 'good.ui.label.hello'));
        self::assertSame('bad.ui.label.hello', $translator->translate('acme/bad', 'bad.ui.label.hello'), 'The catalog of a failed module is invisible.');
    }

    #[Test]
    public function aSiblingDirectoryWithTheSamePrefixIsOutsideTheModule(): void
    {
        $registries = new RegistrySet();
        RegistryCatalogSource::define($registries);
        mkdir($this->sandbox->dir . '/mod', 0700, true);
        $sibling = $this->catalogDir('mod-evil', 'x');
        $registries->addAll('acme/mod', [new \ChartaVacua\Kernel\Registry\Contribution(RegistryCatalogSource::REGISTRY, RegistryCatalogSource::KEY, $sibling)]);
        $reporter = new RecordingReporter();

        $source = new RegistryCatalogSource([], $registries, ['acme/mod' => $this->sandbox->dir . '/mod'], $reporter);

        self::assertSame([], $source->catalogDirectories());
        self::assertSame(1, count($reporter->reports));
    }

    #[Test]
    public function nonStringOtherKeysAndUnknownRootsAreHandled(): void
    {
        $registries = new RegistrySet();
        RegistryCatalogSource::define($registries);
        $dir = $this->catalogDir('mod', 'x');
        $registries->addAll('acme/a', [new \ChartaVacua\Kernel\Registry\Contribution(RegistryCatalogSource::REGISTRY, RegistryCatalogSource::KEY, 42)]);
        $registries->addAll('acme/b', [new \ChartaVacua\Kernel\Registry\Contribution(RegistryCatalogSource::REGISTRY, 'other', $dir)]);
        $registries->addAll('acme/c', [new \ChartaVacua\Kernel\Registry\Contribution(RegistryCatalogSource::REGISTRY, RegistryCatalogSource::KEY, $dir)]);
        $reporter = new RecordingReporter();

        $source = new RegistryCatalogSource([], $registries, ['acme/a' => $this->sandbox->dir, 'acme/b' => $this->sandbox->dir], $reporter);

        self::assertSame([], $source->catalogDirectories());
        sort($reporter->reports);
        self::assertSame(['i18n.catalog.path_outside_module acme/a - -', 'i18n.catalog.path_outside_module acme/c - -'], $reporter->reports);
    }
}
