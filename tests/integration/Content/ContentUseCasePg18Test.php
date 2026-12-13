<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Content;

use ChartaVacua\Tests\Fixtures\Content\ContentUseCaseCases;

require_once __DIR__ . '/../../fixtures/content/ContentUseCaseCases.php';

/** The content use cases on PostgreSQL 18. */
final class ContentUseCasePg18Test extends ContentUseCaseCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG18_DSN';
    }
}
