<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Database;

use ChartaVacua\Database\DatabaseSettings;
use PDO;

/**
 * A temporary database on one of the real engines of compose.yaml.
 *
 * Created for one test class and dropped afterwards, so a test class gets a
 * clean schema without touching the shared `charta_test` database. The
 * environment is mandatory: a missing variable fails instead of skipping.
 */
final class TestDatabase
{
    private function __construct(
        private readonly PDO $admin,
        public readonly string $name,
        private readonly string $host,
        private readonly int $port,
        private readonly string $user,
        private readonly string $password,
    ) {}

    /**
     * @param string $dsnVariable CHARTA_TEST_PG18_DSN or CHARTA_TEST_PG19_DSN
     */
    public static function create(string $dsnVariable): self
    {
        $dsn = getenv($dsnVariable);
        $user = getenv('CHARTA_TEST_PG_USER');
        $password = getenv('CHARTA_TEST_PG_PASSWORD');
        if (!is_string($dsn) || !is_string($user) || !is_string($password)) {
            throw new \RuntimeException(sprintf('Environment variables %s, CHARTA_TEST_PG_USER and CHARTA_TEST_PG_PASSWORD are required. Start the engines with "podman compose up -d pg18 pg19".', $dsnVariable));
        }
        $parts = [];
        foreach (explode(';', substr($dsn, strlen('pgsql:'))) as $pair) {
            [$key, $value] = explode('=', $pair, 2) + [1 => ''];
            $parts[$key] = $value;
        }

        $admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $name = 'charta_t_' . bin2hex(random_bytes(6));
        $admin->exec('CREATE DATABASE ' . $name);

        return new self($admin, $name, $parts['host'] ?? 'localhost', (int) ($parts['port'] ?? 5432), $user, $password);
    }

    public function settings(int $statementTimeoutMs = 30000): DatabaseSettings
    {
        return new DatabaseSettings($this->host, $this->port, $this->name, $this->user, $this->password, 'prefer', '', '', $statementTimeoutMs);
    }

    /** Raw PDO connection to the temporary database, for tests that need a second session. */
    public function pdo(): PDO
    {
        return new PDO(
            sprintf('pgsql:host=%s;port=%d;dbname=%s', $this->host, $this->port, $this->name),
            $this->user,
            $this->password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    public function host(): string
    {
        return $this->host;
    }

    public function port(): int
    {
        return $this->port;
    }

    public function user(): string
    {
        return $this->user;
    }

    public function password(): string
    {
        return $this->password;
    }

    public function drop(): void
    {
        $this->admin->exec('DROP DATABASE IF EXISTS ' . $this->name . ' WITH (FORCE)');
    }
}
