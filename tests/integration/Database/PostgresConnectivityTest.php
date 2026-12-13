<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Database;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Checks that the real PostgreSQL engines from compose.yaml accept PDO connections.
 *
 * The environment is mandatory: a missing DSN fails the test instead of skipping it,
 * so a misconfigured environment cannot pass silently.
 */
final class PostgresConnectivityTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int}>
     */
    public static function engineProvider(): iterable
    {
        yield 'PostgreSQL 18' => ['CHARTA_TEST_PG18_DSN', 18];
        yield 'PostgreSQL 19' => ['CHARTA_TEST_PG19_DSN', 19];
    }

    #[Test]
    #[DataProvider('engineProvider')]
    public function connectsToEngineWithExpectedVersionAndEncoding(string $envVar, int $expectedMajor): void
    {
        $dsn = getenv($envVar);
        self::assertIsString(
            $dsn,
            sprintf('Environment variable %s is required. Start the engines with "podman compose up -d pg18 pg19".', $envVar),
        );
        self::assertNotSame('', $dsn, sprintf('Environment variable %s must not be empty.', $envVar));

        $user = getenv('CHARTA_TEST_PG_USER');
        $password = getenv('CHARTA_TEST_PG_PASSWORD');
        self::assertIsString($user, 'Environment variable CHARTA_TEST_PG_USER is required.');
        self::assertIsString($password, 'Environment variable CHARTA_TEST_PG_PASSWORD is required.');

        $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        $versionNum = (int) self::scalar($pdo, 'SHOW server_version_num');
        self::assertSame($expectedMajor, intdiv($versionNum, 10000), 'Unexpected PostgreSQL major version.');

        $encoding = self::scalar($pdo, 'SHOW server_encoding');
        self::assertSame('UTF8', $encoding, 'Server encoding must be UTF8.');
    }

    /**
     * Runs a query that returns one scalar value.
     *
     * PDO raises exceptions in ERRMODE_EXCEPTION, so a failed query never returns false here.
     * The check only narrows the type for static analysis.
     */
    private static function scalar(PDO $pdo, string $sql): string
    {
        $statement = $pdo->query($sql);
        self::assertNotFalse($statement, sprintf('Query failed: %s', $sql));

        $value = $statement->fetchColumn();
        self::assertIsString($value, sprintf('Query returned no string value: %s', $sql));

        return $value;
    }
}
