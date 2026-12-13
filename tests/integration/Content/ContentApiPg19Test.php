<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Content;

use ChartaVacua\Tests\Fixtures\Content\ContentApiCases;

require_once __DIR__ . '/../../fixtures/content/ContentApiCases.php';

/** The content HTTP API on PostgreSQL 19. */
final class ContentApiPg19Test extends ContentApiCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG19_DSN';
    }
}
