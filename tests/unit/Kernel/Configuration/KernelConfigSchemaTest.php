<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Kernel\Configuration;

use ChartaVacua\Kernel\Configuration\ConfigErrorCode;
use ChartaVacua\Kernel\Configuration\ConfigLoader;
use ChartaVacua\Kernel\Configuration\ConfigSource;
use ChartaVacua\Kernel\Configuration\InvalidConfiguration;
use ChartaVacua\Kernel\Configuration\KernelConfigSchema;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(KernelConfigSchema::class)]
final class KernelConfigSchemaTest extends TestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            is_file($file) && unlink($file);
        }
    }

    private function file(string $json): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cvks');
        self::assertIsString($path);
        file_put_contents($path, $json);
        $this->tempFiles[] = $path;

        return $path;
    }

    private static function value(\ChartaVacua\Kernel\Configuration\Configuration $config, string $key): mixed
    {
        return match ($key) {
            KernelConfigSchema::MARKER_TTL, KernelConfigSchema::MAX_BODY_BYTES => $config->int($key),
            KernelConfigSchema::SUPPORTED_LOCALES, KernelConfigSchema::HTTP_ALLOWED_ORIGINS, KernelConfigSchema::HTTP_CORS_ALLOWED_ORIGINS, KernelConfigSchema::HTTP_TRUSTED_PROXIES => $config->stringList($key),
            default => $config->string($key),
        };
    }

    /**
     * @return iterable<string, array{string, mixed, string, mixed, string}> key, default, file JSON, file value, env name
     */
    public static function keys(): iterable
    {
        yield 'state_dir' => [KernelConfigSchema::STATE_DIR, 'var/state', '{"kernel":{"state_dir":"/srv/state"}}', '/srv/state', 'CHARTA_KERNEL__STATE_DIR'];
        yield 'marker_ttl' => [KernelConfigSchema::MARKER_TTL, 60, '{"kernel":{"marker_ttl":5}}', 5, 'CHARTA_KERNEL__MARKER_TTL'];
        yield 'default_locale' => [KernelConfigSchema::DEFAULT_LOCALE, 'en', '{"i18n":{"default_locale":"it"}}', 'it', 'CHARTA_I18N__DEFAULT_LOCALE'];
        yield 'supported_locales' => [KernelConfigSchema::SUPPORTED_LOCALES, ['en'], '{"i18n":{"supported_locales":["en","it"]}}', ['en', 'it'], 'CHARTA_I18N__SUPPORTED_LOCALES'];
        yield 'max_body_bytes' => [KernelConfigSchema::MAX_BODY_BYTES, 1048576, '{"http":{"max_body_bytes":2048}}', 2048, 'CHARTA_HTTP__MAX_BODY_BYTES'];
        yield 'allowed_origins' => [KernelConfigSchema::HTTP_ALLOWED_ORIGINS, [], '{"http":{"allowed_origins":["https://example.com"]}}', ['https://example.com'], 'CHARTA_HTTP__ALLOWED_ORIGINS'];
        yield 'cors_allowed_origins' => [KernelConfigSchema::HTTP_CORS_ALLOWED_ORIGINS, [], '{"http":{"cors":{"allowed_origins":["https://app.example.com"]}}}', ['https://app.example.com'], 'CHARTA_HTTP__CORS__ALLOWED_ORIGINS'];
        yield 'trusted_proxies' => [KernelConfigSchema::HTTP_TRUSTED_PROXIES, [], '{"http":{"trusted_proxies":["192.168.0.0/16"]}}', ['192.168.0.0/16'], 'CHARTA_HTTP__TRUSTED_PROXIES'];
    }

    #[Test]
    #[DataProvider('keys')]
    public function defaultsApplyWithoutFileOrEnvironment(string $key, mixed $default, string $json, mixed $fileValue, string $envName): void
    {
        self::assertSame($envName, ConfigLoader::environmentName($key));
        $this->assertDefault($key, $default);
    }

    private function assertDefault(string $key, mixed $default): void
    {
        $config = (new ConfigLoader())->load(KernelConfigSchema::create(), null, []);

        self::assertSame($default, self::value($config, $key));
        self::assertSame(ConfigSource::Default, $config->source($key));
    }

    #[Test]
    #[DataProvider('keys')]
    public function fileOverridesTheDefault(string $key, mixed $default, string $json, mixed $expected, string $envName): void
    {
        $config = (new ConfigLoader())->load(KernelConfigSchema::create(), $this->file($json), []);

        self::assertSame($expected, self::value($config, $key));
        self::assertSame(ConfigSource::File, $config->source($key));
    }

    #[Test]
    public function environmentOverridesTheFileForEveryKey(): void
    {
        $env = [
            'CHARTA_KERNEL__STATE_DIR' => '/env/state',
            'CHARTA_KERNEL__MARKER_TTL' => '7',
            'CHARTA_I18N__DEFAULT_LOCALE' => 'it',
            'CHARTA_I18N__SUPPORTED_LOCALES' => '["it","en"]',
            'CHARTA_HTTP__MAX_BODY_BYTES' => '4096',
        ];
        $file = $this->file('{"kernel":{"marker_ttl":5}}');

        $config = (new ConfigLoader())->load(KernelConfigSchema::create(), $file, $env);

        self::assertSame('/env/state', self::value($config, KernelConfigSchema::STATE_DIR));
        self::assertSame(7, self::value($config, KernelConfigSchema::MARKER_TTL));
        self::assertSame('it', self::value($config, KernelConfigSchema::DEFAULT_LOCALE));
        self::assertSame(['it', 'en'], self::value($config, KernelConfigSchema::SUPPORTED_LOCALES));
        self::assertSame(4096, self::value($config, KernelConfigSchema::MAX_BODY_BYTES));
        self::assertSame(ConfigSource::Environment, $config->source(KernelConfigSchema::MARKER_TTL));
    }

    /**
     * @return iterable<string, array{string, string, string}> JSON file, key, expected code value
     */
    public static function invalidFileValues(): iterable
    {
        yield 'state_dir int' => ['{"kernel":{"state_dir":5}}', KernelConfigSchema::STATE_DIR, ConfigErrorCode::TypeMismatch->value];
        yield 'marker_ttl string' => ['{"kernel":{"marker_ttl":"60"}}', KernelConfigSchema::MARKER_TTL, ConfigErrorCode::TypeMismatch->value];
        yield 'marker_ttl zero' => ['{"kernel":{"marker_ttl":0}}', KernelConfigSchema::MARKER_TTL, ConfigErrorCode::OutOfRange->value];
        yield 'default_locale list' => ['{"i18n":{"default_locale":["en"]}}', KernelConfigSchema::DEFAULT_LOCALE, ConfigErrorCode::TypeMismatch->value];
        yield 'supported_locales string' => ['{"i18n":{"supported_locales":"en"}}', KernelConfigSchema::SUPPORTED_LOCALES, ConfigErrorCode::TypeMismatch->value];
        yield 'supported_locales mixed' => ['{"i18n":{"supported_locales":["en",1]}}', KernelConfigSchema::SUPPORTED_LOCALES, ConfigErrorCode::TypeMismatch->value];
        yield 'max_body_bytes float' => ['{"http":{"max_body_bytes":1.5}}', KernelConfigSchema::MAX_BODY_BYTES, ConfigErrorCode::TypeMismatch->value];
        yield 'trusted_proxies string' => ['{"http":{"trusted_proxies":"192.168.0.1"}}', KernelConfigSchema::HTTP_TRUSTED_PROXIES, ConfigErrorCode::TypeMismatch->value];
        yield 'allowed_origins string' => ['{"http":{"allowed_origins":"https://example.com"}}', KernelConfigSchema::HTTP_ALLOWED_ORIGINS, ConfigErrorCode::TypeMismatch->value];
        yield 'max_body_bytes zero' => ['{"http":{"max_body_bytes":0}}', KernelConfigSchema::MAX_BODY_BYTES, ConfigErrorCode::OutOfRange->value];
    }

    #[Test]
    #[DataProvider('invalidFileValues')]
    public function invalidFileValueIsRejected(string $json, string $key, string $code): void
    {
        try {
            (new ConfigLoader())->load(KernelConfigSchema::create(), $this->file($json), []);
            self::fail('Expected InvalidConfiguration.');
        } catch (InvalidConfiguration $e) {
            self::assertCount(1, $e->violations);
            self::assertSame($key, $e->violations[0]->key);
            self::assertSame($code, $e->violations[0]->code->value);
        }
    }

    /**
     * @return iterable<string, array{string, string, string}> env name, value, expected code value
     */
    public static function invalidEnvironmentValues(): iterable
    {
        yield 'marker_ttl text' => ['CHARTA_KERNEL__MARKER_TTL', 'abc', ConfigErrorCode::TypeMismatch->value];
        yield 'marker_ttl zero' => ['CHARTA_KERNEL__MARKER_TTL', '0', ConfigErrorCode::OutOfRange->value];
        yield 'max_body_bytes text' => ['CHARTA_HTTP__MAX_BODY_BYTES', '1MB', ConfigErrorCode::TypeMismatch->value];
        yield 'supported_locales not json' => ['CHARTA_I18N__SUPPORTED_LOCALES', 'en,it', ConfigErrorCode::TypeMismatch->value];
        yield 'supported_locales not strings' => ['CHARTA_I18N__SUPPORTED_LOCALES', '[1]', ConfigErrorCode::TypeMismatch->value];
    }

    #[Test]
    #[DataProvider('invalidEnvironmentValues')]
    public function invalidEnvironmentValueIsRejected(string $name, string $value, string $code): void
    {
        try {
            (new ConfigLoader())->load(KernelConfigSchema::create(), null, [$name => $value]);
            self::fail('Expected InvalidConfiguration.');
        } catch (InvalidConfiguration $e) {
            self::assertCount(1, $e->violations);
            self::assertSame($code, $e->violations[0]->code->value);
            self::assertSame(ConfigSource::Environment, $e->violations[0]->source);
        }
    }
}
