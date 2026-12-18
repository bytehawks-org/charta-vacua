<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Identity;

use ChartaVacua\Tests\Fixtures\Identity\IdentityRoleCases;

require_once __DIR__ . '/../../fixtures/identity/IdentityRoleCases.php';

/** Roles, role service, authorizer and MFA enrolment policy on PostgreSQL 18. */
final class IdentityRolePg18Test extends IdentityRoleCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG18_DSN';
    }
}
