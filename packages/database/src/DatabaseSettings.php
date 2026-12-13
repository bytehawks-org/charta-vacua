<?php

declare(strict_types=1);

namespace ChartaVacua\Database;

use ChartaVacua\Kernel\Configuration\ConfigErrorCode;
use ChartaVacua\Kernel\Configuration\Configuration;
use ChartaVacua\Kernel\Configuration\ConfigViolation;
use ChartaVacua\Kernel\Configuration\InvalidConfiguration;
use ChartaVacua\Kernel\Configuration\KernelConfigSchema;

/**
 * Database configuration (ADR-023 section 2).
 *
 * Building the object never fails for a missing host or name: `/healthz`, the
 * recovery commands and installations without a database must still boot.
 * {@see self::assertConnectable()} runs when a connection is requested.
 * Empty strings mean "not set". The passwords never leave the object through
 * `var_dump()` or serialization of debug output.
 */
final readonly class DatabaseSettings
{
    /**
     * @param string $migrationUser empty means "use the runtime credentials"
     * @param string $migrationPassword empty means "use the runtime credentials"
     */
    public function __construct(
        public string $host,
        public int $port,
        public string $name,
        public string $user,
        #[\SensitiveParameter]
        public string $password,
        public string $sslmode,
        public string $migrationUser,
        #[\SensitiveParameter]
        public string $migrationPassword,
        public int $statementTimeoutMs,
    ) {}

    public static function fromConfiguration(Configuration $config): self
    {
        return new self(
            $config->string(KernelConfigSchema::DB_HOST),
            $config->int(KernelConfigSchema::DB_PORT),
            $config->string(KernelConfigSchema::DB_NAME),
            $config->string(KernelConfigSchema::DB_USER),
            $config->string(KernelConfigSchema::DB_PASSWORD),
            $config->string(KernelConfigSchema::DB_SSLMODE),
            $config->string(KernelConfigSchema::DB_MIGRATION_USER),
            $config->string(KernelConfigSchema::DB_MIGRATION_PASSWORD),
            $config->int(KernelConfigSchema::DB_STATEMENT_TIMEOUT_MS),
        );
    }

    /**
     * Checks that a connection can be built. Violations hold key names only.
     *
     * @throws InvalidConfiguration when host or name is missing, or holds a character that is unsafe in a DSN
     */
    public function assertConnectable(): void
    {
        $violations = [];
        foreach ([KernelConfigSchema::DB_HOST => $this->host, KernelConfigSchema::DB_NAME => $this->name] as $key => $value) {
            if ($value === '') {
                $violations[] = new ConfigViolation(ConfigErrorCode::MissingRequired, $key, null);
            } elseif (preg_match('/[;\x00-\x20\x7f]/', $value) === 1) {
                // A ";" or a space would add DSN parameters.
                $violations[] = new ConfigViolation(ConfigErrorCode::NotAllowed, $key, null);
            }
        }
        if ($violations !== []) {
            throw new InvalidConfiguration($violations);
        }
    }

    /**
     * Settings that use the migration credentials, when they are set.
     */
    public function forMigration(): self
    {
        return new self(
            $this->host,
            $this->port,
            $this->name,
            $this->migrationUser !== '' ? $this->migrationUser : $this->user,
            $this->migrationUser !== '' ? $this->migrationPassword : $this->password,
            $this->sslmode,
            $this->migrationUser,
            $this->migrationPassword,
            $this->statementTimeoutMs,
        );
    }

    /**
     * The PDO DSN. It holds no credentials.
     */
    public function dsn(): string
    {
        return sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=%s', $this->host, $this->port, $this->name, $this->sslmode);
    }

    /**
     * @return array<string, string|int>
     */
    public function __debugInfo(): array
    {
        return [
            'host' => $this->host,
            'port' => $this->port,
            'name' => $this->name,
            'user' => $this->user,
            'password' => '***',
            'sslmode' => $this->sslmode,
            'migrationUser' => $this->migrationUser,
            'migrationPassword' => '***',
            'statementTimeoutMs' => $this->statementTimeoutMs,
        ];
    }
}
