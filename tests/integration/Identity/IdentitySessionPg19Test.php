<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Identity;

use ChartaVacua\Tests\Fixtures\Identity\IdentitySessionCases;

require_once __DIR__ . '/../../fixtures/identity/IdentitySessionCases.php';

/** Sessions, throttling and pruning on PostgreSQL 19. */
final class IdentitySessionPg19Test extends IdentitySessionCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG19_DSN';
    }
}
