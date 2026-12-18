<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Identity;

use ChartaVacua\Tests\Fixtures\Identity\IdentityMigrationCases;

require_once __DIR__ . '/../../fixtures/identity/IdentityMigrationCases.php';

/** The identity Migration tests on PostgreSQL 19. */
final class IdentityMigrationPg19Test extends IdentityMigrationCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG19_DSN';
    }
}
