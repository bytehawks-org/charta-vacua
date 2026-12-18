<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Identity;

use ChartaVacua\Database\DatabaseSettings;
use ChartaVacua\Database\PdoConnection;
use ChartaVacua\Tests\Fixtures\Database\MigratedDatabase;

require_once __DIR__ . '/../database/MigratedDatabase.php';

/**
 * A temporary PostgreSQL database with every core migration applied (identity included).
 * Used once per test class; {@see self::clear()} gives each test empty identity tables.
 */
final class IdentityDatabase
{
    private function __construct(private readonly MigratedDatabase $db) {}

    /**
     * @param string $dsnVariable CHARTA_TEST_PG18_DSN or CHARTA_TEST_PG19_DSN
     */
    public static function create(string $dsnVariable): self
    {
        return new self(MigratedDatabase::create($dsnVariable));
    }

    public function connection(): PdoConnection
    {
        $env = $this->db->env();

        return new PdoConnection(new DatabaseSettings(
            $env['CHARTA_DATABASE__HOST'],
            (int) $env['CHARTA_DATABASE__PORT'],
            $env['CHARTA_DATABASE__NAME'],
            $env['CHARTA_DATABASE__USER'],
            $env['CHARTA_DATABASE__PASSWORD'],
            'prefer',
            '',
            '',
            30000,
        ));
    }

    /**
     * @return array<string, string> environment for the composition root and peer processes (includes the test secret key)
     */
    public function env(): array
    {
        return $this->db->env();
    }

    /** Empties the identity tables (test database only). */
    public function clear(): void
    {
        $c = $this->connection();
        $c->execute('DELETE FROM cv_identity_audit');
        $c->execute('DELETE FROM cv_identity_throttle');
        $c->execute('DELETE FROM cv_identity_password_reset');
        // Sessions go with their user (cascade).
        $c->execute('DELETE FROM cv_identity_user');
    }

    public function drop(): void
    {
        $this->db->drop();
    }
}
