<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Content;

use ChartaVacua\Content\ContentSettings;
use ChartaVacua\Core\SettingsLoader;
use ChartaVacua\Kernel\Configuration\ConfigErrorCode;
use ChartaVacua\Kernel\Configuration\ConfigLoader;
use ChartaVacua\Kernel\Configuration\InvalidConfiguration;
use ChartaVacua\Kernel\Configuration\KernelConfigSchema;
use ChartaVacua\Tests\TestSecretKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ContentSettings::class)]
final class ContentSettingsTest extends TestCase
{
    /**
     * @param array<string, string> $env
     */
    private static function settings(array $env): ContentSettings
    {
        return ContentSettings::fromConfiguration((new ConfigLoader())->load(KernelConfigSchema::create(), null, $env));
    }

    #[Test]
    public function theDefaultsAreEnglishOnly(): void
    {
        $policy = self::settings([])->policy;

        self::assertSame(['en'], array_map('strval', $policy->locales));
        self::assertSame('en', $policy->default->value);
        self::assertSame([], $policy->fallback);
    }

    #[Test]
    public function readsTheKeysFromTheEnvironment(): void
    {
        $policy = self::settings([
            'CHARTA_CONTENT__LOCALES' => '["en","it","it-CH"]',
            'CHARTA_CONTENT__DEFAULT_LOCALE' => 'it',
            'CHARTA_CONTENT__FALLBACK' => '{"it-CH":["it","en"],"it":["en"]}',
        ])->policy;

        self::assertSame(['en', 'it', 'it-CH'], array_map('strval', $policy->locales));
        self::assertSame('it', $policy->default->value);
        self::assertSame(['it-CH', 'it'], array_keys($policy->fallback));
        self::assertSame(['it', 'en'], array_map('strval', $policy->fallback['it-CH']));
    }

    #[Test]
    public function normalizesTheCaseOfTags(): void
    {
        $policy = self::settings(['CHARTA_CONTENT__LOCALES' => '["en","IT-ch"]', 'CHARTA_CONTENT__FALLBACK' => '{"it-ch":["EN"]}'])->policy;

        self::assertSame(['en', 'it-CH'], array_map('strval', $policy->locales));
        self::assertSame(['en'], array_map('strval', $policy->fallback['it-CH']));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function invalid(): iterable
    {
        yield 'bad locale tag' => [['CHARTA_CONTENT__LOCALES' => '["en","not a tag"]'], 'content.locales'];
        yield 'duplicate locale' => [['CHARTA_CONTENT__LOCALES' => '["en","EN"]'], 'content.locales'];
        yield 'empty locale list' => [['CHARTA_CONTENT__LOCALES' => '[]', 'CHARTA_CONTENT__DEFAULT_LOCALE' => 'en'], 'content.locales'];
        yield 'default not in the list' => [['CHARTA_CONTENT__DEFAULT_LOCALE' => 'it'], 'content.default_locale'];
        yield 'default is not a tag' => [['CHARTA_CONTENT__DEFAULT_LOCALE' => 'x'], 'content.default_locale'];
        yield 'source not configured' => [['CHARTA_CONTENT__LOCALES' => '["en"]', 'CHARTA_CONTENT__FALLBACK' => '{"it":["en"]}'], 'content.fallback'];
        yield 'source is not a tag' => [['CHARTA_CONTENT__LOCALES' => '["en"]', 'CHARTA_CONTENT__FALLBACK' => '{"not a tag":["en"]}'], 'content.fallback'];
        yield 'target not configured' => [['CHARTA_CONTENT__LOCALES' => '["en","it"]', 'CHARTA_CONTENT__FALLBACK' => '{"it":["de"]}'], 'content.fallback'];
        yield 'fallback to itself' => [['CHARTA_CONTENT__LOCALES' => '["en","it"]', 'CHARTA_CONTENT__FALLBACK' => '{"it":["it"]}'], 'content.fallback'];
        yield 'duplicate target' => [['CHARTA_CONTENT__LOCALES' => '["en","it","de"]', 'CHARTA_CONTENT__FALLBACK' => '{"it":["en","en"]}'], 'content.fallback'];
        yield 'two keys for one source' => [['CHARTA_CONTENT__LOCALES' => '["en","it","de"]', 'CHARTA_CONTENT__FALLBACK' => '{"it":["en"],"IT":["de"]}'], 'content.fallback'];
    }

    /**
     * The shape of `content.fallback` is checked by the kernel map type, before the locale rules.
     *
     * @return iterable<string, array{array<string, string>}>
     */
    public static function badShape(): iterable
    {
        yield 'fallback is a list' => [['CHARTA_CONTENT__LOCALES' => '["en","it"]', 'CHARTA_CONTENT__FALLBACK' => '["it"]']];
        yield 'old string rule form' => [['CHARTA_CONTENT__LOCALES' => '["en","it"]', 'CHARTA_CONTENT__FALLBACK' => '["it=en"]']];
        yield 'chain is a string' => [['CHARTA_CONTENT__LOCALES' => '["en","it"]', 'CHARTA_CONTENT__FALLBACK' => '{"it":"en"}']];
        yield 'empty chain' => [['CHARTA_CONTENT__LOCALES' => '["en","it"]', 'CHARTA_CONTENT__FALLBACK' => '{"it":[]}']];
    }

    /**
     * @param array<string, string> $env
     */
    #[Test]
    #[DataProvider('badShape')]
    public function rejectsAFallbackOfTheWrongShape(array $env): void
    {
        try {
            self::settings($env);
            self::fail('Expected InvalidConfiguration.');
        } catch (InvalidConfiguration $e) {
            self::assertSame(['content.fallback'], array_map(static fn($v): string => $v->key, $e->violations));
            self::assertSame(ConfigErrorCode::TypeMismatch, $e->violations[0]->code);
        }
    }

    /**
     * @param array<string, string> $env
     */
    #[Test]
    #[DataProvider('invalid')]
    public function rejectsAnInvalidSetting(array $env, string $key): void
    {
        try {
            self::settings($env);
            self::fail('Expected InvalidConfiguration.');
        } catch (InvalidConfiguration $e) {
            $keys = array_map(static fn($v): string => $v->key, $e->violations);
            self::assertContains($key, $keys);
            self::assertSame(ConfigErrorCode::NotAllowed, $e->violations[0]->code);
        }
    }

    #[Test]
    public function theViolationNamesTheKeyAndNeverTheValue(): void
    {
        try {
            self::settings(['CHARTA_CONTENT__LOCALES' => '["en","zz-secret-value-1"]']);
            self::fail('Expected InvalidConfiguration.');
        } catch (InvalidConfiguration $e) {
            self::assertStringNotContainsString('secret-value-1', $e->getMessage());
            self::assertStringNotContainsString('secret-value-1', serialize(array_map(static fn($v): array => [$v->key, $v->code->value], $e->violations)));
        }
    }

    #[Test]
    public function aFileValueIsUsedAndTheExampleConfigurationIsValid(): void
    {
        $root = dirname(__DIR__, 3);
        $dir = sys_get_temp_dir() . '/charta-content-cfg-' . bin2hex(random_bytes(6));
        mkdir($dir . '/config', 0700, true);
        try {
            copy($root . '/config/charta.example.json', $dir . '/config/charta.json');

            $settings = SettingsLoader::load($dir, TestSecretKey::env());

            self::assertSame('en', $settings->content->policy->default->value);
        } finally {
            @unlink($dir . '/config/charta.json');
            @rmdir($dir . '/config');
            @rmdir($dir);
        }
    }
}
