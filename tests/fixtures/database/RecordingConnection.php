<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Database;

use ChartaVacua\Database\TransactionalConnection;

/**
 * A connection for unit tests: it records every statement and its parameters, and answers `fetchAll` from a fixed list.
 */
final class RecordingConnection implements TransactionalConnection
{
    /** @var list<array{sql: string, params: array<string, mixed>}> */
    public array $statements = [];

    private bool $open = false;

    /**
     * @param list<array<string, scalar|null>> $rows
     */
    public function __construct(private readonly array $rows = []) {}

    public function execute(string $sql, array $params = []): int
    {
        $this->statements[] = ['sql' => $sql, 'params' => $params];

        return 1;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $this->statements[] = ['sql' => $sql, 'params' => $params];

        return $this->rows;
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        $this->statements[] = ['sql' => $sql, 'params' => $params];

        return $this->rows[0] ?? null;
    }

    public function begin(): void
    {
        $this->open = true;
    }

    public function commit(): void
    {
        $this->open = false;
    }

    public function rollBack(): void
    {
        $this->open = false;
    }

    public function inTransaction(): bool
    {
        return $this->open;
    }
}
