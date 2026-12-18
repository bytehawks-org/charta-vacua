<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Core;

use ChartaVacua\Core\Application;
use ChartaVacua\Kernel\Lifecycle\ComponentState;
use ChartaVacua\Kernel\Lifecycle\JsonFileComponentStateStore;
use ChartaVacua\Tests\Fixtures\Core\BrokenModule;
use ChartaVacua\Tests\Fixtures\Core\Counter;
use ChartaVacua\Tests\Fixtures\Core\GoodModule;
use ChartaVacua\Tests\Fixtures\Core\ProjectRoot;
use ChartaVacua\Tests\TestSecretKey;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/core/Support.php';

/**
 * CLI side of the composition root, on a temporary project root.
 */
#[CoversNothing]
final class ApplicationCliTest extends TestCase
{
    private ProjectRoot $root;

    protected function setUp(): void
    {
        $this->root = new ProjectRoot();
        Counter::$instances = 0;
    }

    protected function tearDown(): void
    {
        $this->root->remove();
    }

    /**
     * @param list<string> $argv
     * @param array<string, string> $env
     *
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private function cli(array $argv, array $env = []): array
    {
        $out = fopen('php://memory', 'w+b');
        $err = fopen('php://memory', 'w+b');
        self::assertIsResource($out);
        self::assertIsResource($err);
        $app = new Application($this->root->dir, [...TestSecretKey::env(), ...$env], static function (string $line): void {});
        $code = $app->runCli($argv, $out, $err);
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    #[Test]
    public function installAndEnableWorkOnAFreshlyCopiedExtensionWithoutBoot(): void
    {
        $this->root->extension('good', 'acme/good', GoodModule::class);

        [$code, $out] = $this->cli(['component:install', 'acme/good']);
        self::assertSame(0, $code, $out);
        [$code] = $this->cli(['component:enable', 'acme/good']);
        self::assertSame(0, $code);

        $store = new JsonFileComponentStateStore($this->root->stateDir());
        self::assertSame(ComponentState::Enabled, $store->get('acme/good')?->state);
        self::assertSame(0, Counter::$instances, 'The recovery path must not create module instances.');
    }

    #[Test]
    public function componentListShowsTheCoreAndDiscoveredExtensions(): void
    {
        $this->root->extension('good', 'acme/good', GoodModule::class);

        [$code, $out] = $this->cli(['component:list']);

        self::assertSame(0, $code);
        self::assertStringContainsString("charta/core\tcore", $out);
        self::assertStringContainsString("acme/good\tvalidated", $out);
    }

    #[Test]
    public function recoveryWorksWhileAnEnabledModuleBreaksTheBoot(): void
    {
        $this->root->extension('broken', 'acme/broken', BrokenModule::class);
        $this->cli(['component:install', 'acme/broken']);
        $this->cli(['component:enable', 'acme/broken']);
        // A normal command boots the modules and marks the broken one Failed.
        [$code] = $this->cli(['list']);
        self::assertSame(0, $code);
        $store = new JsonFileComponentStateStore($this->root->stateDir());
        self::assertSame(ComponentState::Failed, $store->get('acme/broken')?->state);

        Counter::$instances = 0;
        [$code, $out, $err] = $this->cli(['component:disable', 'acme/broken']);

        self::assertSame(0, $code, $out . $err);
        self::assertSame(ComponentState::Disabled, $store->get('acme/broken')->state);
        self::assertSame(0, Counter::$instances);
    }

    #[Test]
    public function moduleCommandsAppearAfterTheModuleIsEnabled(): void
    {
        $this->root->extension('good', 'acme/good', GoodModule::class);
        [, $before] = $this->cli(['list']);
        self::assertStringNotContainsString('ext:hello', $before);
        $this->cli(['component:install', 'acme/good']);
        $this->cli(['component:enable', 'acme/good']);

        [$code, $out] = $this->cli(['ext:hello']);
        [, $list] = $this->cli(['list']);

        self::assertSame(0, $code);
        self::assertSame("hello from extension\n", $out);
        self::assertStringContainsString('ext:hello', $list);
    }

    #[Test]
    public function invalidConfigurationExitsWith78AndNamesKeysOnly(): void
    {
        [$code, $out, $err] = $this->cli(['list'], ['CHARTA_I18N__DEFAULT_LOCALE' => 'zz9-secret']);

        self::assertSame(78, $code);
        self::assertSame('', $out);
        self::assertStringContainsString('kernel.config.invalid', $err);
        self::assertStringContainsString('kernel.config.not_allowed_value key=i18n.default_locale source=environment', $err);
        self::assertStringNotContainsString('secret', $err);
    }

    #[Test]
    public function recoveryCommandsAlsoExit78OnInvalidConfiguration(): void
    {
        [$code] = $this->cli(['component:list'], ['CHARTA_KERNEL__MARKER_TTL' => '0']);

        self::assertSame(78, $code);
    }

    #[Test]
    public function brokenStateStoreReportsItsOwnCodeForOrdinaryAndRecoveryCommands(): void
    {
        mkdir($this->root->stateDir(), 0700, true);
        file_put_contents($this->root->stateDir() . '/components.json', '{broken');

        // The CLI shows the real cause of the boot failure, not a generic core failure.
        [$code, , $err] = $this->cli(['ext:hello']);
        self::assertSame(1, $code);
        self::assertStringContainsString('kernel.state.corrupt', $err);
        self::assertStringNotContainsString('kernel.lifecycle.core_failed', $err);

        // The recovery commands report the state error instead of booting.
        [$code, , $err] = $this->cli(['component:list']);
        self::assertSame(1, $code);
        self::assertStringContainsString('kernel.state.corrupt', $err);
    }

    #[Test]
    public function outputFollowsTheEnvironmentLocale(): void
    {
        [, $en] = $this->cli(['component:list'], ['LANG' => 'en_US.UTF-8']);
        [, $it] = $this->cli(['component:list'], ['LANG' => 'it_IT.UTF-8', 'CHARTA_I18N__SUPPORTED_LOCALES' => '["en","it"]']);

        self::assertStringContainsString('STATE', $en);
        self::assertStringContainsString('STATO', $it);
    }

    #[Test]
    public function invalidManifestInExtensionsDoesNotBreakTheRecoveryPath(): void
    {
        $this->root->rawExtension('junk', '{not json');
        $this->root->extension('good', 'acme/good', GoodModule::class);

        [$code, $out] = $this->cli(['component:list']);

        self::assertSame(0, $code);
        self::assertStringContainsString('acme/good', $out);
    }
}
