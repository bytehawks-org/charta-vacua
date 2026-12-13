<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Content;

use ChartaVacua\Tests\Fixtures\Content\ContentCliCases;

require_once __DIR__ . '/../../fixtures/content/ContentCliCases.php';

/** The content commands on PostgreSQL 19. */
final class ContentCliPg19Test extends ContentCliCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG19_DSN';
    }
}
