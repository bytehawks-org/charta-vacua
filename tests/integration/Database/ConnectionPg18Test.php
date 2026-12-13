<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Database;

use ChartaVacua\Tests\Fixtures\Database\ConnectionCases;

require_once __DIR__ . '/../../fixtures/database/ConnectionCases.php';

/** Connection cases on PostgreSQL 18. */
final class ConnectionPg18Test extends ConnectionCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG18_DSN';
    }

    protected static function expectedMajor(): int
    {
        return 18;
    }
}
