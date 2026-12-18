<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Identity;

use ChartaVacua\Tests\Fixtures\Identity\IdentityUserAdminRaceCases;

require_once __DIR__ . '/../../fixtures/identity/IdentityUserAdminRaceCases.php';

/** Unique-violation races and the batched role query of the user admin service on PostgreSQL 19. */
final class IdentityUserAdminRacePg19Test extends IdentityUserAdminRaceCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG19_DSN';
    }
}
