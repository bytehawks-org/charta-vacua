<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Database;

use ChartaVacua\Core\SettingsLoader;
use ChartaVacua\Tests\TestSecretKey;
use ChartaVacua\Database\DatabaseSettings;
use ChartaVacua\Database\PdoConnection;
use ChartaVacua\Kernel\Configuration\ConfigErrorCode;
use ChartaVacua\Kernel\Configuration\ConfigLoader;
use ChartaVacua\Kernel\Configuration\InvalidConfiguration;
use ChartaVacua\Kernel\Configuration\KernelConfigSchema;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(DatabaseSettings::class)]
#[CoversClass(KernelConfigSchema::class)]
#[CoversClass(PdoConnection::class)]
final class DatabaseSettingsTest extends TestCase
{
    /**
     * @param array<string, string> $env
     */
    private static function settings(array $env = []): DatabaseSettings
    {
        $config = (new ConfigLoader())->load(KernelConfigSchema::create(), null, $env);

        return DatabaseSettings::fromConfiguration($config);
    }

    #[Test]
    public function defaultsMatchTheAdr(): void
    {
        $s = self::settings();

        self::assertSame(5432, $s->port);
        self::assertSame('prefer', $s->sslmode);
        self::assertSame(30000, $s->statementTimeoutMs);
        self::assertSame('', $s->host);
        self::assertSame('', $s->migrationUser);
    }

    #[Test]
    public function environmentNamesFollowTheConvention(): void
    {
        $s = self::settings([
            'CHARTA_DATABASE__HOST' => 'db.example.com',
            'CHARTA_DATABASE__PORT' => '6543',
            'CHARTA_DATABASE__NAME' => 'cv',
            'CHARTA_DATABASE__USER' => 'u',
            'CHARTA_DATABASE__PASSWORD' => 'p',
            'CHARTA_DATABASE__SSLMODE' => 'verify-full',
            'CHARTA_DATABASE__MIGRATION_USER' => 'mu',
            'CHARTA_DATABASE__MIGRATION_PASSWORD' => 'mp',
            'CHARTA_DATABASE__STATEMENT_TIMEOUT_MS' => '500',
        ]);

        self::assertSame('pgsql:host=db.example.com;port=6543;dbname=cv;sslmode=verify-full', $s->dsn());
        self::assertSame('p', $s->password);
        self::assertSame(500, $s->statementTimeoutMs);
        self::assertSame('mu', $s->forMigration()->user);
        self::assertSame('mp', $s->forMigration()->password);
    }

    #[Test]
    public function migrationCredentialsFallBackToTheRuntimeOnes(): void
    {
        $s = self::settings(['CHARTA_DATABASE__USER' => 'u', 'CHARTA_DATABASE__PASSWORD' => 'p'])->forMigration();

        self::assertSame('u', $s->user);
        self::assertSame('p', $s->password);
    }

    #[Test]
    public function theSettingsAreBuiltWithoutHostAndName(): void
    {
        // The application must boot without a database (healthz, recovery commands).
        $settings = SettingsLoader::load(dirname(__DIR__, 3), TestSecretKey::env());

        self::assertSame('', $settings->database->host);
    }

    #[Test]
    public function aMissingHostOrNameFailsOnlyWhenAConnectionIsRequested(): void
    {
        $connection = new PdoConnection(self::settings());
        self::assertFalse($connection->inTransaction()); // Constructing and asking never connects.

        try {
            $connection->fetchOne('SELECT 1');
            self::fail('Expected InvalidConfiguration.');
        } catch (InvalidConfiguration $e) {
            $keys = array_map(static fn($v): string => $v->key, $e->violations);
            self::assertSame([KernelConfigSchema::DB_HOST, KernelConfigSchema::DB_NAME], $keys);
            self::assertSame(ConfigErrorCode::MissingRequired, $e->violations[0]->code);
        }
    }

    #[Test]
    public function aDsnInjectionInHostOrNameIsRejected(): void
    {
        $s = self::settings(['CHARTA_DATABASE__HOST' => 'h;sslmode=disable', 'CHARTA_DATABASE__NAME' => 'db']);

        try {
            $s->assertConnectable();
            self::fail('Expected InvalidConfiguration.');
        } catch (InvalidConfiguration $e) {
            self::assertSame(ConfigErrorCode::NotAllowed, $e->violations[0]->code);
            self::assertStringNotContainsString('sslmode=disable', $e->getMessage());
        }
    }

    #[Test]
    public function invalidValuesAreRejectedByTheSchema(): void
    {
        foreach (['CHARTA_DATABASE__PORT' => '0', 'CHARTA_DATABASE__SSLMODE' => 'bogus', 'CHARTA_DATABASE__STATEMENT_TIMEOUT_MS' => '-1'] as $name => $value) {
            try {
                self::settings([$name => $value]);
                self::fail('Expected InvalidConfiguration for ' . $name);
            } catch (InvalidConfiguration) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function thePasswordsNeverAppearInDiagnostics(): void
    {
        $env = ['CHARTA_DATABASE__PASSWORD' => 'pw-secret-1', 'CHARTA_DATABASE__MIGRATION_PASSWORD' => 'pw-secret-2'];
        $config = (new ConfigLoader())->load(KernelConfigSchema::create(), null, $env);

        self::assertSame('***', $config->redacted()[KernelConfigSchema::DB_PASSWORD]);
        self::assertSame('***', $config->redacted()[KernelConfigSchema::DB_MIGRATION_PASSWORD]);

        ob_start();
        var_dump(DatabaseSettings::fromConfiguration($config));
        $dump = (string) ob_get_clean();
        self::assertStringNotContainsString('pw-secret', $dump);
    }
}
