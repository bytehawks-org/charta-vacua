<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Database;

use ChartaVacua\Database\Connection;
use PHPUnit\Framework\Assert;

/**
 * Checks that a table has the common audit schema of ADR-026 section 4: columns, types, nullability, defaults, the
 * primary key, the CHECK constraints on `actor_kind` and `outcome`, and the index on `(occurred_at DESC, id DESC)`.
 * Every module that adds an audit table (`cv_<module>_audit`) calls it from its own migration test.
 *
 * It reads the PostgreSQL catalogs; the schema itself is plain SQL in each module migration (ADR-023).
 */
final class AuditSchemaAssertion
{
    /** column => [data_type, is_nullable] */
    private const array COLUMNS = [
        'id' => ['uuid', 'NO'],
        'occurred_at' => ['timestamp with time zone', 'NO'],
        'actor_id' => ['uuid', 'YES'],
        'actor_kind' => ['text', 'NO'],
        'action' => ['text', 'NO'],
        'resource_type' => ['text', 'YES'],
        'resource_id' => ['text', 'YES'],
        'outcome' => ['text', 'NO'],
        'correlation_id' => ['text', 'YES'],
        'details' => ['jsonb', 'NO'],
    ];

    private function __construct() {}

    public static function assertConforms(Connection $connection, string $table): void
    {
        $rows = $connection->fetchAll(
            'SELECT column_name, data_type, is_nullable, column_default FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = :t ORDER BY ordinal_position',
            ['t' => $table],
        );
        $actual = [];
        foreach ($rows as $row) {
            $actual[(string) $row['column_name']] = [(string) $row['data_type'], (string) $row['is_nullable']];
        }
        Assert::assertSame(self::COLUMNS, $actual, $table . ': the columns differ from the common audit schema.');

        $default = $connection->fetchOne("SELECT column_default FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = :t AND column_name = 'details'", ['t' => $table]);
        Assert::assertSame("'{}'::jsonb", $default['column_default'] ?? null, $table . ': details must default to an empty object.');

        $primary = $connection->fetchAll(
            "SELECT a.attname FROM pg_index i JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = ANY (i.indkey) WHERE i.indrelid = CAST(:t AS regclass) AND i.indisprimary",
            ['t' => $table],
        );
        Assert::assertSame([['attname' => 'id']], $primary, $table . ': the primary key must be id.');

        $checks = '';
        foreach ($connection->fetchAll("SELECT pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conrelid = CAST(:t AS regclass) AND contype = 'c'", ['t' => $table]) as $row) {
            $checks .= $row['def'] . "\n";
        }
        foreach (['user', 'token', 'cli', 'system'] as $kind) {
            Assert::assertStringContainsString("'" . $kind . "'", $checks, $table . ': actor_kind must allow ' . $kind);
        }
        foreach (['success', 'denied', 'failure'] as $outcome) {
            Assert::assertStringContainsString("'" . $outcome . "'", $checks, $table . ': outcome must allow ' . $outcome);
        }
        Assert::assertStringContainsString('actor_kind', $checks);
        Assert::assertStringContainsString('outcome', $checks);

        $indexes = '';
        foreach ($connection->fetchAll('SELECT indexdef FROM pg_indexes WHERE schemaname = current_schema() AND tablename = :t', ['t' => $table]) as $row) {
            $indexes .= $row['indexdef'] . "\n";
        }
        Assert::assertStringContainsString('(occurred_at DESC, id DESC)', $indexes, $table . ': the ordering index is missing.');
    }
}
