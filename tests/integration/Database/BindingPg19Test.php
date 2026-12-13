<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Database;

use ChartaVacua\Tests\Fixtures\Database\BindingCases;

require_once __DIR__ . '/../../fixtures/database/BindingCases.php';

/** Binding cases on PostgreSQL 19. */
final class BindingPg19Test extends BindingCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG19_DSN';
    }
}
