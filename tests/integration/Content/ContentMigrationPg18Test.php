<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Content;

use ChartaVacua\Tests\Fixtures\Content\ContentMigrationCases;

require_once __DIR__ . '/../../fixtures/content/ContentMigrationCases.php';

/** The content migration on PostgreSQL 18. */
final class ContentMigrationPg18Test extends ContentMigrationCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG18_DSN';
    }
}
