<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Core;

use ChartaVacua\Tests\Fixtures\Core\ApiDocsCases;

require_once __DIR__ . '/../../fixtures/core/ApiDocsCases.php';

/** The served API documentation on PostgreSQL 18. */
final class ApiDocsPg18Test extends ApiDocsCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG18_DSN';
    }
}
