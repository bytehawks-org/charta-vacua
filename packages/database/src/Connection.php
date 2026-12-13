<?php

declare(strict_types=1);

namespace ChartaVacua\Database;

/**
 * Data access contract for core modules (ADR-023 section 3). PDO stays behind it.
 *
 * Parameters are always bound by name and by type: `int`, `bool`, `null`,
 * `float` and `string`; a `\Stringable` (for example {@see Uuid}) binds as its
 * text. SQL text never contains values. Dynamic identifiers come from an
 * allowlist and pass through {@see Dialect::quoteIdentifier()}.
 *
 * Every method throws {@see DatabaseException} on failure. The exception holds
 * the SQLSTATE only, never the SQL or a value.
 */
interface Connection
{
    /**
     * Runs a statement and returns the number of affected rows.
     *
     * @param array<string, scalar|null|\Stringable> $params named parameters, with or without the leading colon
     *
     * @throws DatabaseException
     */
    public function execute(string $sql, array $params = []): int;

    /**
     * @param array<string, scalar|null|\Stringable> $params named parameters
     *
     * @return list<array<string, scalar|null>>
     *
     * @throws DatabaseException
     */
    public function fetchAll(string $sql, array $params = []): array;

    /**
     * @param array<string, scalar|null|\Stringable> $params named parameters
     *
     * @return array<string, scalar|null>|null the first row, or null when there is none
     *
     * @throws DatabaseException
     */
    public function fetchOne(string $sql, array $params = []): ?array;
}
