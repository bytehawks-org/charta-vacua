<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Database;

use ChartaVacua\Tests\Fixtures\Database\TransactionCases;

require_once __DIR__ . '/../../fixtures/database/TransactionCases.php';

/** Transaction cases on PostgreSQL 18. */
final class TransactionPg18Test extends TransactionCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG18_DSN';
    }
}
