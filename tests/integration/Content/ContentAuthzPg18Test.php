<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Content;

use ChartaVacua\Tests\Fixtures\Content\ContentAuthzCases;

require_once __DIR__ . '/../../fixtures/content/ContentAuthzCases.php';

/** Content authorization, publishing and audit on PostgreSQL 18. */
final class ContentAuthzPg18Test extends ContentAuthzCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG18_DSN';
    }
}
