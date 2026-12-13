<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Database;

use ChartaVacua\Tests\Fixtures\Database\MigratorCases;

require_once __DIR__ . '/../../fixtures/database/MigratorCases.php';

/** Migrator cases on PostgreSQL 19. */
final class MigratorPg19Test extends MigratorCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG19_DSN';
    }
}
