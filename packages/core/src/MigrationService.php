<?php

declare(strict_types=1);

namespace ChartaVacua\Core;

use ChartaVacua\Database\DatabaseSettings;
use ChartaVacua\Database\Migration\MigrationDiscovery;
use ChartaVacua\Database\Migration\MigrationModule;
use ChartaVacua\Database\Migration\Migrator;
use ChartaVacua\Database\PdoConnection;

/**
 * Builds the migrator for the core modules (`charta/core` and, from E11,
 * `charta/content`).
 *
 * Nothing here opens a connection: {@see PdoConnection} is lazy. The migrator
 * for `migrate` uses the migration credentials and no statement timeout (a
 * `CREATE INDEX CONCURRENTLY` can take long). The migrator for `/readyz` uses
 * the runtime credentials and the configured timeout.
 *
 * Non-core modules are not migrated here: their migrations come with the
 * extension lifecycle (M5).
 */
final class MigrationService
{
    /**
     * @param string $coreRoot module root of `charta/core` (the directory with its `module.json`)
     * @param list<MigrationModule> $additionalModules the other core modules that own migrations (for example `charta/content`)
     */
    public function __construct(
        private readonly DatabaseSettings $settings,
        private readonly string $coreRoot,
        private readonly array $additionalModules = [],
    ) {}

    /** The migrator for the `migrate` and `migrate:status` commands. */
    public function forMigration(): Migrator
    {
        $s = $this->settings->forMigration();
        $noTimeout = new DatabaseSettings($s->host, $s->port, $s->name, $s->user, $s->password, $s->sslmode, $s->migrationUser, $s->migrationPassword, 0);

        return new Migrator(new PdoConnection($noTimeout), $this->modules());
    }

    /** The migrator for the readiness probe (runtime credentials). */
    public function forReadiness(): Migrator
    {
        return new Migrator(new PdoConnection($this->settings), $this->modules());
    }

    /**
     * True when the database is part of readiness: it is configured, or a core
     * module ships migration files. A project without both has nothing to check
     * and `/readyz` keeps its previous meaning.
     */
    public function isRequired(): bool
    {
        if ($this->settings->host !== '' || $this->settings->name !== '') {
            return true;
        }
        $discovery = new MigrationDiscovery();
        foreach ($this->modules() as $module) {
            try {
                if ($discovery->discover($module) !== []) {
                    return true;
                }
            } catch (\Throwable) {
                return true; // Invalid files must not pass as "nothing to check".
            }
        }

        return false;
    }

    /**
     * @return list<MigrationModule>
     */
    public function modules(): array
    {
        return [new MigrationModule(CoreModule::OWNER, $this->coreRoot), ...$this->additionalModules];
    }
}
