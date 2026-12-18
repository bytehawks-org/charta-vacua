<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Identity;

use ChartaVacua\Tests\Fixtures\Identity\IdentityRoleHttpCases;

require_once __DIR__ . '/../../fixtures/identity/IdentityRoleHttpCases.php';

/** Role commands and the MFA enrolment barrier on PostgreSQL 19. */
final class IdentityRoleHttpPg19Test extends IdentityRoleHttpCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG19_DSN';
    }
}
