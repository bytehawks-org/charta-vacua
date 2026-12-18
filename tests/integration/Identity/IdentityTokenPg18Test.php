<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Identity;

use ChartaVacua\Tests\Fixtures\Identity\IdentityTokenCases;

require_once __DIR__ . '/../../fixtures/identity/IdentityTokenCases.php';

/** Personal access tokens on PostgreSQL 18. */
final class IdentityTokenPg18Test extends IdentityTokenCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG18_DSN';
    }
}
