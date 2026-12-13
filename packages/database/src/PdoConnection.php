<?php

declare(strict_types=1);

namespace ChartaVacua\Database;

use ChartaVacua\Database\Migration\ScriptConnection;
use ChartaVacua\Kernel\Configuration\InvalidConfiguration;
use PDO;
use PDOException;
use PDOStatement;

/**
 * PDO connection to PostgreSQL 18 or newer (ADR-023 section 3).
 *
 * The connection opens lazily, at the first statement or transaction call. The
 * constructor never touches the network, so `/healthz` and the configuration
 * checks never need a database. On connect the session gets exception mode,
 * native prepared statements, native types, UTF-8, UTC, the application name
 * and the statement timeout. A server older than 18 is refused.
 *
 * Failures become {@see DatabaseException} with the SQLSTATE only. The `$sql`
 * and `$params` arguments are marked sensitive, so they are redacted from stack
 * traces even when `zend.exception_ignore_args` is off.
 */
final class PdoConnection implements ScriptConnection
{
    private const int MIN_SERVER_VERSION_NUM = 180000;
    private const string APPLICATION_NAME = 'charta';

    private ?PDO $pdo = null;

    public function __construct(private readonly DatabaseSettings $settings) {}

    /**
     * @throws DatabaseException
     * @throws InvalidConfiguration when host or name is missing (first use only)
     */
    public function execute(#[\SensitiveParameter] string $sql, #[\SensitiveParameter] array $params = []): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    /**
     * @throws DatabaseException
     * @throws InvalidConfiguration when host or name is missing (first use only)
     */
    public function fetchAll(#[\SensitiveParameter] string $sql, #[\SensitiveParameter] array $params = []): array
    {
        /** @var list<array<string, scalar|null>> $rows */
        $rows = $this->run($sql, $params)->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /**
     * @throws DatabaseException
     * @throws InvalidConfiguration when host or name is missing (first use only)
     */
    public function fetchOne(#[\SensitiveParameter] string $sql, #[\SensitiveParameter] array $params = []): ?array
    {
        /** @var array<string, scalar|null>|false $row */
        $row = $this->run($sql, $params)->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * Sends a whole SQL file with one `PDO::exec()` call (migrations only).
     *
     * @throws DatabaseException
     * @throws InvalidConfiguration when host or name is missing (first use only)
     */
    public function executeScript(#[\SensitiveParameter] string $sql): void
    {
        $this->guard(fn(): int|false => $this->pdo()->exec($sql));
    }

    public function begin(): void
    {
        $this->guard(fn(): bool => $this->pdo()->beginTransaction());
    }

    public function commit(): void
    {
        $this->guard(fn(): bool => $this->pdo()->commit());
    }

    public function rollBack(): void
    {
        $this->guard(fn(): bool => $this->pdo()->rollBack());
    }

    public function inTransaction(): bool
    {
        return $this->pdo !== null && $this->pdo->inTransaction();
    }

    /**
     * Closes the session. The next statement opens a new one.
     */
    public function disconnect(): void
    {
        $this->pdo = null;
    }

    /**
     * Prepares, binds by name and by type, and executes.
     *
     * @param array<string, scalar|null|\Stringable> $params
     */
    private function run(#[\SensitiveParameter] string $sql, #[\SensitiveParameter] array $params): PDOStatement
    {
        $bound = [];
        foreach ($params as $name => $value) {
            $bound[] = [self::parameterName($name), ...self::typed($value)];
        }

        return $this->guard(function () use ($sql, $bound): PDOStatement {
            $statement = $this->pdo()->prepare($sql);
            foreach ($bound as [$name, $value, $type]) {
                $statement->bindValue($name, $value, $type);
            }
            $statement->execute();

            return $statement;
        });
    }

    /**
     * @return non-empty-string
     *
     * @throws DatabaseException when the name is not a plain parameter name
     */
    private static function parameterName(string $name): string
    {
        $name = ltrim($name, ':');
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
            throw new DatabaseException(DatabaseErrorCode::InvalidParameter, 'A parameter name is not valid.');
        }

        return ':' . $name;
    }

    /**
     * @return array{string|int|bool|null, int}
     *
     * @throws DatabaseException for a type that has no binding
     */
    private static function typed(mixed $value): array
    {
        return match (true) {
            $value === null => [null, PDO::PARAM_NULL],
            is_int($value) => [$value, PDO::PARAM_INT],
            is_bool($value) => [$value, PDO::PARAM_BOOL],
            is_string($value) => [$value, PDO::PARAM_STR],
            is_float($value) => [self::floatText($value), PDO::PARAM_STR],
            $value instanceof \Stringable => [(string) $value, PDO::PARAM_STR],
            default => throw new DatabaseException(DatabaseErrorCode::InvalidParameter, 'A parameter has an unsupported type.'),
        };
    }

    /** Locale-independent text of a float. PostgreSQL parses "NAN" and "INF" as well. */
    private static function floatText(float $value): string
    {
        return match (true) {
            is_nan($value) => 'NaN',
            is_infinite($value) => $value > 0 ? 'Infinity' : '-Infinity',
            default => var_export($value, true),
        };
    }

    /**
     * Runs a driver call and turns a driver failure into a {@see DatabaseException}.
     *
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return T
     */
    private function guard(\Closure $call): mixed
    {
        try {
            return $call();
        } catch (PDOException $e) {
            throw DatabaseException::fromSqlState(self::sqlStateOf($e));
        }
    }

    /**
     * Reads the SQLSTATE of a driver failure.
     *
     * pdo_pgsql reports a lost connection as SQLSTATE "HY000" with driver code 7
     * (PGRES_FATAL_ERROR), because libpq has no server SQLSTATE for it. That case
     * is mapped to "08006" (connection failure), so the transaction manager can
     * recognize an unknown commit outcome. Verified on PostgreSQL 18 and 19 by the
     * integration tests.
     */
    private static function sqlStateOf(PDOException $e): ?string
    {
        $state = $e->errorInfo[0] ?? $e->getCode();
        if ($state === 'HY000' && ($e->errorInfo[1] ?? null) === 7) {
            return '08006';
        }

        return is_string($state) && preg_match('/^[0-9A-Z]{5}$/', $state) === 1 ? $state : null;
    }

    private function pdo(): PDO
    {
        return $this->pdo ??= $this->connect();
    }

    private function connect(): PDO
    {
        $this->settings->assertConnectable();

        try {
            $pdo = new PDO(
                $this->settings->dsn(),
                $this->settings->user !== '' ? $this->settings->user : null,
                $this->settings->user !== '' ? $this->settings->password : null,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_STRINGIFY_FETCHES => false,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ],
            );
            $pdo->exec(sprintf(
                "SET client_encoding TO 'UTF8'; SET TimeZone TO 'UTC'; SET application_name TO '%s'; SET statement_timeout TO %d",
                self::APPLICATION_NAME,
                $this->settings->statementTimeoutMs,
            ));
            $version = $pdo->query('SHOW server_version_num');
            $versionNum = $version === false ? 0 : (int) $version->fetchColumn();
        } catch (PDOException $e) {
            throw DatabaseException::fromSqlState(self::sqlStateOf($e), DatabaseErrorCode::ConnectionFailed);
        }

        if ($versionNum < self::MIN_SERVER_VERSION_NUM) {
            throw new DatabaseException(DatabaseErrorCode::UnsupportedVersion, 'PostgreSQL 18 or newer is required.');
        }

        return $pdo;
    }
}
