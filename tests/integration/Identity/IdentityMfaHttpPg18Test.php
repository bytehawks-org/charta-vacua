<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Identity;

use ChartaVacua\Tests\Fixtures\Identity\IdentityMfaHttpCases;

require_once __DIR__ . '/../../fixtures/identity/IdentityMfaHttpCases.php';

/** TOTP endpoints, the MFA login step and the reset CLI on PostgreSQL 18. */
final class IdentityMfaHttpPg18Test extends IdentityMfaHttpCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG18_DSN';
    }
}
