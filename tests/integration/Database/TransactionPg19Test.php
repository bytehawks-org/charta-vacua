<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Database;

use ChartaVacua\Tests\Fixtures\Database\TransactionCases;

require_once __DIR__ . '/../../fixtures/database/TransactionCases.php';

/** Transaction cases on PostgreSQL 19. */
final class TransactionPg19Test extends TransactionCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG19_DSN';
    }
}
