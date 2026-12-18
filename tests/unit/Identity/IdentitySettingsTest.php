<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity;

use ChartaVacua\Core\SettingsLoader;
use ChartaVacua\Identity\IdentityConfigSchema;
use ChartaVacua\Identity\IdentitySettings;
use ChartaVacua\Kernel\Configuration\ConfigErrorCode;
use ChartaVacua\Kernel\Configuration\ConfigLoader;
use ChartaVacua\Kernel\Configuration\ConfigSchema;
use ChartaVacua\Kernel\Configuration\InvalidConfiguration;
use ChartaVacua\Kernel\Configuration\KernelConfigSchema;
use ChartaVacua\Tests\TestSecretKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(IdentitySettings::class)]
#[CoversClass(IdentityConfigSchema::class)]
final class IdentitySettingsTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/charta-identity-cfg-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/config', 0700, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->dir . '/config/charta.json');
        @rmdir($this->dir . '/config');
        @rmdir($this->dir);
    }

    /**
     * @param array<string, string> $env
     */
    private static function settings(array $env, ?string $file = null): IdentitySettings
    {
        $path = null;
        if ($file !== null) {
            $path = tempnam(sys_get_temp_dir(), 'cvid');
            self::assertIsString($path);
            file_put_contents($path, $file);
        }
        try {
            $config = (new ConfigLoader())->load(new ConfigSchema([...KernelConfigSchema::options(), ...IdentityConfigSchema::options()]), $path, $env);
        } finally {
            $path !== null && unlink($path);
        }

        return IdentitySettings::fromConfiguration($config);
    }

    #[Test]
    public function aValidKeyAndTheDefaultCostsAreAccepted(): void
    {
        $settings = self::settings(TestSecretKey::env());

        self::assertSame(32, strlen($settings->secretKey->derive('throttle')));
        self::assertStringContainsString('$argon2id$', $settings->hasher->hash('correct horse battery staple'));
    }

    #[Test]
    public function aMissingKeyIsAConfigurationErrorThatNamesTheKey(): void
    {
        try {
            self::settings([]);
            self::fail('Expected InvalidConfiguration.');
        } catch (InvalidConfiguration $e) {
            self::assertSame(ConfigErrorCode::MissingRequired, $e->violations[0]->code);
            self::assertSame('app.secret_key', $e->violations[0]->key);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badKeys(): iterable
    {
        yield 'not base64' => ['this-secret-is-not-base64!!'];
        yield '31 bytes' => [base64_encode(str_repeat('s', 31))];
        yield '33 bytes' => [base64_encode(str_repeat('s', 33))];
    }

    #[Test]
    #[DataProvider('badKeys')]
    public function aBadKeyIsRejectedWithoutItsValue(string $value): void
    {
        try {
            self::settings(['CHARTA_APP__SECRET_KEY' => $value]);
            self::fail('Expected InvalidConfiguration.');
        } catch (InvalidConfiguration $e) {
            self::assertSame(ConfigErrorCode::NotAllowed, $e->violations[0]->code);
            self::assertSame('app.secret_key', $e->violations[0]->key);
            self::assertStringNotContainsString($value, $e->getMessage());
            self::assertStringNotContainsString($value, print_r($e->violations, true));
        }
    }

    #[Test]
    public function aKeyInTheJsonFileIsRejectedEvenWhenTheEnvironmentHasOne(): void
    {
        try {
            self::settings(TestSecretKey::env(), '{"app":{"secret_key":"' . TestSecretKey::BASE64 . '"}}');
            self::fail('Expected InvalidConfiguration.');
        } catch (InvalidConfiguration $e) {
            self::assertSame(ConfigErrorCode::EnvOnly, $e->violations[0]->code);
            self::assertStringNotContainsString(TestSecretKey::BASE64, $e->getMessage());
        }
    }

    #[Test]
    public function aKeyInTheFileIsRejectedThroughTheSettingsLoader(): void
    {
        file_put_contents($this->dir . '/config/charta.json', '{"app":{"secret_key":"' . TestSecretKey::BASE64 . '"}}');

        $this->expectException(InvalidConfiguration::class);

        SettingsLoader::load($this->dir, TestSecretKey::env());
    }

    #[Test]
    public function argon2OptionsComeFromTheFileAndTheEnvironment(): void
    {
        $file = '{"identity":{"password":{"argon2":{"memory_cost":64,"time_cost":2,"threads":1}}}}';

        $fromFile = self::settings(TestSecretKey::env(), $file)->hasher->hash('correct horse battery staple');
        $fromEnv = self::settings([...TestSecretKey::env(), 'CHARTA_IDENTITY__PASSWORD__ARGON2__MEMORY_COST' => '128'], $file)->hasher->hash('correct horse battery staple');

        self::assertStringContainsString('m=64,t=2,p=1', $fromFile);
        self::assertStringContainsString('m=128,t=2,p=1', $fromEnv);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function badArgon2(): iterable
    {
        yield 'memory too low' => [['CHARTA_IDENTITY__PASSWORD__ARGON2__MEMORY_COST' => '7']];
        yield 'memory too high' => [['CHARTA_IDENTITY__PASSWORD__ARGON2__MEMORY_COST' => '1048577']];
        yield 'time zero' => [['CHARTA_IDENTITY__PASSWORD__ARGON2__TIME_COST' => '0']];
        yield 'threads zero' => [['CHARTA_IDENTITY__PASSWORD__ARGON2__THREADS' => '0']];
        yield 'threads too high' => [['CHARTA_IDENTITY__PASSWORD__ARGON2__THREADS' => '17']];
        yield 'not an integer' => [['CHARTA_IDENTITY__PASSWORD__ARGON2__TIME_COST' => 'fast']];
        yield 'memory below 8 KiB per thread' => [['CHARTA_IDENTITY__PASSWORD__ARGON2__MEMORY_COST' => '15', 'CHARTA_IDENTITY__PASSWORD__ARGON2__THREADS' => '2']];
    }

    /**
     * @param array<string, string> $env
     */
    #[Test]
    #[DataProvider('badArgon2')]
    public function badArgon2OptionsAreRejected(array $env): void
    {
        $this->expectException(InvalidConfiguration::class);

        self::settings([...TestSecretKey::env(), ...$env]);
    }

    #[Test]
    public function mfaDefaultsAreTheDocumentedOnes(): void
    {
        $settings = self::settings(TestSecretKey::env());

        self::assertSame('Charta Vacua', $settings->mfaIssuer);
        self::assertSame(['admin'], $settings->mfaRequiredRoles);
    }

    #[Test]
    public function mfaOptionsComeFromTheFileAndTheEnvironment(): void
    {
        $file = '{"identity":{"mfa":{"issuer":"Example CMS","required_roles":["admin","editor"]}}}';

        $fromFile = self::settings(TestSecretKey::env(), $file);
        $fromEnv = self::settings([...TestSecretKey::env(), 'CHARTA_IDENTITY__MFA__ISSUER' => 'Env Issuer'], $file);

        self::assertSame('Example CMS', $fromFile->mfaIssuer);
        self::assertSame(['admin', 'editor'], $fromFile->mfaRequiredRoles);
        self::assertSame('Env Issuer', $fromEnv->mfaIssuer);
        self::assertSame([], self::settings(TestSecretKey::env(), '{"identity":{"mfa":{"required_roles":[]}}}')->mfaRequiredRoles);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badMfa(): iterable
    {
        yield 'empty issuer' => ['{"identity":{"mfa":{"issuer":""}}}', 'identity.mfa.issuer'];
        yield 'issuer with colon' => ['{"identity":{"mfa":{"issuer":"A:B"}}}', 'identity.mfa.issuer'];
        yield 'issuer with control character' => ['{"identity":{"mfa":{"issuer":"A\\nB"}}}', 'identity.mfa.issuer'];
        yield 'issuer too long' => ['{"identity":{"mfa":{"issuer":"' . str_repeat('a', 65) . '"}}}', 'identity.mfa.issuer'];
        yield 'role in upper case' => ['{"identity":{"mfa":{"required_roles":["Admin"]}}}', 'identity.mfa.required_roles'];
        yield 'role with space' => ['{"identity":{"mfa":{"required_roles":["site admin"]}}}', 'identity.mfa.required_roles'];
        yield 'empty role' => ['{"identity":{"mfa":{"required_roles":[""]}}}', 'identity.mfa.required_roles'];
        yield 'too many roles' => ['{"identity":{"mfa":{"required_roles":[' . implode(',', array_map(static fn(int $i): string => '"r' . $i . '"', range(1, 33))) . ']}}}', 'identity.mfa.required_roles'];
    }

    #[Test]
    #[DataProvider('badMfa')]
    public function badMfaOptionsAreRejectedWithTheirKey(string $file, string $key): void
    {
        try {
            self::settings(TestSecretKey::env(), $file);
            self::fail('Expected InvalidConfiguration.');
        } catch (InvalidConfiguration $e) {
            self::assertSame($key, $e->violations[0]->key);
        }
    }
}
