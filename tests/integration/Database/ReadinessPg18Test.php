<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Database;

use ChartaVacua\Tests\Fixtures\Database\ReadinessCases;

require_once __DIR__ . '/../../fixtures/database/ReadinessCases.php';

/** Readiness and migrate commands on PostgreSQL 18. */
final class ReadinessPg18Test extends ReadinessCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG18_DSN';
    }
}
