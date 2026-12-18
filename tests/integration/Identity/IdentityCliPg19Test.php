<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Identity;

use ChartaVacua\Tests\Fixtures\Identity\IdentityCliCases;

require_once __DIR__ . '/../../fixtures/identity/IdentityCliCases.php';

/** The identity commands on PostgreSQL 19. */
final class IdentityCliPg19Test extends IdentityCliCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG19_DSN';
    }
}
