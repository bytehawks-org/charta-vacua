<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Database;

use ChartaVacua\Core\Application;
use ChartaVacua\Tests\Fixtures\Core\ProjectRoot;
use ChartaVacua\Tests\TestSecretKey;
use PHPUnit\Framework\Assert;

require_once __DIR__ . '/TestDatabase.php';
require_once __DIR__ . '/../core/Support.php';

/**
 * A temporary PostgreSQL database with every core migration applied through
 * the composition root (`migrate`).
 *
 * Since `charta/content` ships its first migration, `/readyz` needs a database
 * (ADR-023 section 6). Composition root tests that expect a ready instance use
 * this fixture. The engine is PostgreSQL 18; the engine matrix is covered by the
 * `*Pg18Test` and `*Pg19Test` classes.
 */
final class MigratedDatabase
{
    private function __construct(private readonly TestDatabase $db) {}

    /**
     * The migrate run uses its own scratch project root, so it never writes
     * into the root of the calling test.
     */
    public static function create(string $dsnVariable = 'CHARTA_TEST_PG18_DSN'): self
    {
        $self = new self(TestDatabase::create($dsnVariable));
        $out = fopen('php://memory', 'w+b');
        $err = fopen('php://memory', 'w+b');
        Assert::assertIsResource($out);
        Assert::assertIsResource($err);
        $scratch = new ProjectRoot();
        try {
            $code = (new Application($scratch->dir, $self->env(), static function (string $line): void {}))->runCli(['migrate'], $out, $err);
        } finally {
            $scratch->remove();
        }
        rewind($err);
        Assert::assertSame(0, $code, (string) stream_get_contents($err));

        return $self;
    }

    /**
     * @return array<string, string> environment that points the application to this database
     */
    public function env(): array
    {
        return [
            'CHARTA_DATABASE__HOST' => $this->db->host(),
            'CHARTA_DATABASE__PORT' => (string) $this->db->port(),
            'CHARTA_DATABASE__NAME' => $this->db->name,
            'CHARTA_DATABASE__USER' => $this->db->user(),
            'CHARTA_DATABASE__PASSWORD' => $this->db->password(),
            ...TestSecretKey::env(),
        ];
    }

    public function drop(): void
    {
        $this->db->drop();
    }
}
