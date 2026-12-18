<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Identity;

use ChartaVacua\Tests\Fixtures\Identity\IdentityTokenHttpCases;

require_once __DIR__ . '/../../fixtures/identity/IdentityTokenHttpCases.php';

/** Token endpoints, Bearer authentication and token CLI on PostgreSQL 19. */
final class IdentityTokenHttpPg19Test extends IdentityTokenHttpCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG19_DSN';
    }
}
