<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Content;

use ChartaVacua\Database\DatabaseSettings;
use ChartaVacua\Database\PdoConnection;
use ChartaVacua\Tests\Fixtures\Database\MigratedDatabase;

require_once __DIR__ . '/../database/MigratedDatabase.php';

/**
 * A temporary PostgreSQL database with the core and content migrations applied.
 * Used once per test class; {@see self::clear()} gives each test empty content tables.
 */
final class ContentDatabase
{
    private function __construct(private readonly MigratedDatabase $db) {}

    /**
     * @param string $dsnVariable CHARTA_TEST_PG18_DSN or CHARTA_TEST_PG19_DSN
     */
    public static function create(string $dsnVariable): self
    {
        return new self(MigratedDatabase::create($dsnVariable));
    }

    /** The settings that point to this database (the runtime credentials). */
    public function settings(int $statementTimeoutMs = 30000): DatabaseSettings
    {
        $env = $this->db->env();

        return new DatabaseSettings(
            $env['CHARTA_DATABASE__HOST'],
            (int) $env['CHARTA_DATABASE__PORT'],
            $env['CHARTA_DATABASE__NAME'],
            $env['CHARTA_DATABASE__USER'],
            $env['CHARTA_DATABASE__PASSWORD'],
            'prefer',
            '',
            '',
            $statementTimeoutMs,
        );
    }

    public function connection(): PdoConnection
    {
        return new PdoConnection($this->settings());
    }

    /**
     * @return array<string, string> environment for the composition root and the peer processes
     */
    public function env(): array
    {
        return $this->db->env();
    }

    /** Empties the content tables (test database only). */
    public function clear(): void
    {
        $c = $this->connection();
        $c->execute('DELETE FROM cv_content_item');
        $c->execute('DELETE FROM cv_content_audit');
        $c->execute('DELETE FROM cv_content_translation_group');
        // Sessions go with their user (cascade); the throttle counters are separate.
        $c->execute('DELETE FROM cv_identity_audit');
        $c->execute('DELETE FROM cv_identity_throttle');
        $c->execute('DELETE FROM cv_identity_user');
    }

    public function drop(): void
    {
        $this->db->drop();
    }
}
