<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Identity;

use ChartaVacua\Tests\Fixtures\Identity\IdentityAuthCases;

require_once __DIR__ . '/../../fixtures/identity/IdentityAuthCases.php';

/** The authentication flow on PostgreSQL 19. */
final class IdentityAuthPg19Test extends IdentityAuthCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG19_DSN';
    }
}
