<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Core;

use ChartaVacua\Core\SettingsLoader;
use ChartaVacua\Kernel\Configuration\InvalidConfiguration;
use ChartaVacua\Kernel\Version;
use ChartaVacua\Tests\Fixtures\Core\ProjectRoot;
use ChartaVacua\Tests\TestSecretKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/core/Support.php';

#[CoversClass(SettingsLoader::class)]
final class SettingsLoaderTest extends TestCase
{
    private ProjectRoot $root;

    protected function setUp(): void
    {
        $this->root = new ProjectRoot();
    }

    protected function tearDown(): void
    {
        $this->root->remove();
    }

    #[Test]
    public function defaultsResolveTheStateDirAgainstTheProjectRoot(): void
    {
        $settings = SettingsLoader::load($this->root->dir, TestSecretKey::env());

        self::assertSame($this->root->dir . '/var/state', $settings->stateDir);
        self::assertSame('en', $settings->defaultLocale->value);
        self::assertSame(60, $settings->markerTtl);
        self::assertSame(1048576, $settings->maxBodyBytes);
    }

    #[Test]
    public function absoluteStateDirIsKept(): void
    {
        $settings = SettingsLoader::load($this->root->dir, [...TestSecretKey::env(), 'CHARTA_KERNEL__STATE_DIR' => '/srv/charta/state/']);

        self::assertSame('/srv/charta/state', $settings->stateDir);
    }

    #[Test]
    public function fileValuesAreRead(): void
    {
        $this->root->config('{"i18n":{"default_locale":"it","supported_locales":["it","en"]}}');

        $settings = SettingsLoader::load($this->root->dir, TestSecretKey::env());

        self::assertSame('it', $settings->defaultLocale->value);
        self::assertSame(['it', 'en'], array_map(static fn($t): string => $t->value, $settings->supportedLocales));
    }

    /**
     * @param array<string, string> $env
     */
    #[Test]
    #[DataProvider('invalidLocales')]
    public function invalidLocaleSettingsAreRejected(array $env): void
    {
        $this->expectException(InvalidConfiguration::class);

        SettingsLoader::load($this->root->dir, [...TestSecretKey::env(), ...$env]);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function invalidLocales(): iterable
    {
        yield 'default is not a tag' => [['CHARTA_I18N__DEFAULT_LOCALE' => 'not a tag']];
        yield 'supported entry is not a tag' => [['CHARTA_I18N__SUPPORTED_LOCALES' => '["en","x_y"]']];
        yield 'default not supported' => [['CHARTA_I18N__DEFAULT_LOCALE' => 'it']];
    }

    #[Test]
    public function coreManifestVersionMatchesTheKernelVersion(): void
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/packages/kernel/module.json'), true, flags: JSON_THROW_ON_ERROR);

        self::assertIsArray($manifest);
        self::assertSame(Version::VALUE, $manifest['version']);
        self::assertSame('charta/core', $manifest['id']);
    }
}
