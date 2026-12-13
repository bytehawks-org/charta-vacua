<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Database;

use ChartaVacua\Tests\Fixtures\Database\ConnectionCases;

require_once __DIR__ . '/../../fixtures/database/ConnectionCases.php';

/** Connection cases on PostgreSQL 19. */
final class ConnectionPg19Test extends ConnectionCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG19_DSN';
    }

    protected static function expectedMajor(): int
    {
        return 19;
    }
}
