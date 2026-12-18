<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Identity;

use ChartaVacua\Tests\Fixtures\Identity\IdentityUserAdminCases;

require_once __DIR__ . '/../../fixtures/identity/IdentityUserAdminCases.php';

/** The admin API of users, roles, reset tokens and tokens of other users on PostgreSQL 19. */
final class IdentityUserAdminPg19Test extends IdentityUserAdminCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG19_DSN';
    }
}
