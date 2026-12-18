<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Identity;

use ChartaVacua\Tests\Fixtures\Identity\IdentityAuthorizationMatrixCases;

require_once __DIR__ . '/../../fixtures/identity/IdentityAuthorizationMatrixCases.php';

/** The authorization matrix against the application on PostgreSQL 19. */
final class IdentityAuthorizationMatrixPg19Test extends IdentityAuthorizationMatrixCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG19_DSN';
    }
}
