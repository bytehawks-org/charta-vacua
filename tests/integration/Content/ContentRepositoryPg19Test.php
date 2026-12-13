<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Content;

use ChartaVacua\Tests\Fixtures\Content\ContentRepositoryCases;

require_once __DIR__ . '/../../fixtures/content/ContentRepositoryCases.php';

/** The content repositories on PostgreSQL 19. */
final class ContentRepositoryPg19Test extends ContentRepositoryCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG19_DSN';
    }
}
