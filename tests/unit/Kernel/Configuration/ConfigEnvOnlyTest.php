<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Kernel\Configuration;

use ChartaVacua\Kernel\Configuration\ConfigErrorCode;
use ChartaVacua\Kernel\Configuration\ConfigLoader;
use ChartaVacua\Kernel\Configuration\ConfigOption;
use ChartaVacua\Kernel\Configuration\ConfigSchema;
use ChartaVacua\Kernel\Configuration\ConfigSource;
use ChartaVacua\Kernel\Configuration\ConfigType;
use ChartaVacua\Kernel\Configuration\InvalidConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ConfigOption::class)]
#[CoversClass(ConfigLoader::class)]
final class ConfigEnvOnlyTest extends TestCase
{
    private string $file = '';

    protected function tearDown(): void
    {
        $this->file !== '' && is_file($this->file) && unlink($this->file);
    }

    private function schema(): ConfigSchema
    {
        return new ConfigSchema([new ConfigOption('app.token', ConfigType::String, secret: true, envOnly: true)]);
    }

    private function file(string $json): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cveo');
        self::assertIsString($path);
        file_put_contents($path, $json);
        $this->file = $path;

        return $path;
    }

    #[Test]
    public function theEnvironmentValueIsAccepted(): void
    {
        $config = (new ConfigLoader())->load($this->schema(), null, ['CHARTA_APP__TOKEN' => 'value-from-env']);

        self::assertSame('value-from-env', $config->string('app.token'));
        self::assertSame(ConfigSource::Environment, $config->source('app.token'));
    }

    #[Test]
    public function aFileValueIsRejectedWithoutReadingItsType(): void
    {
        foreach (['"leaked-secret-value"', '123', '["x"]'] as $json) {
            try {
                (new ConfigLoader())->load($this->schema(), $this->file('{"app":{"token":' . $json . '}}'), ['CHARTA_APP__TOKEN' => 'value-from-env']);
                self::fail('Expected InvalidConfiguration.');
            } catch (InvalidConfiguration $e) {
                self::assertCount(1, $e->violations);
                self::assertSame(ConfigErrorCode::EnvOnly, $e->violations[0]->code);
                self::assertSame('app.token', $e->violations[0]->key);
                self::assertSame(ConfigSource::File, $e->violations[0]->source);
                self::assertStringNotContainsString('leaked-secret-value', $e->getMessage());
            }
        }
    }

    #[Test]
    public function aFileValueDoesNotSatisfyTheRequirement(): void
    {
        $this->expectException(InvalidConfiguration::class);

        (new ConfigLoader())->load($this->schema(), $this->file('{"app":{"token":"x"}}'), []);
    }

    #[Test]
    public function aMissingEnvOnlyValueIsMissingRequired(): void
    {
        try {
            (new ConfigLoader())->load($this->schema(), null, []);
            self::fail('Expected InvalidConfiguration.');
        } catch (InvalidConfiguration $e) {
            self::assertSame(ConfigErrorCode::MissingRequired, $e->violations[0]->code);
        }
    }

    #[Test]
    public function theNewCodeHasAnOwnerAndAStableValue(): void
    {
        self::assertContains('kernel.config.env_only', array_map(static fn(ConfigErrorCode $c): string => $c->value, ConfigErrorCode::cases()));
        self::assertSame('charta/core', ConfigErrorCode::EnvOnly->owner());
    }
}
