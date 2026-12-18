<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Identity;

use ChartaVacua\Tests\Fixtures\Identity\IdentityMfaCases;

require_once __DIR__ . '/../../fixtures/identity/IdentityMfaCases.php';

/** TOTP multi-factor authentication on PostgreSQL 18. */
final class IdentityMfaPg18Test extends IdentityMfaCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG18_DSN';
    }
}
