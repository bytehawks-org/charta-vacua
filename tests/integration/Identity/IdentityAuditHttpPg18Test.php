<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Identity;

use ChartaVacua\Tests\Fixtures\Identity\IdentityAuditHttpCases;

require_once __DIR__ . '/../../fixtures/identity/IdentityAuditHttpCases.php';

/** The audit API and CLI on PostgreSQL 18. */
final class IdentityAuditHttpPg18Test extends IdentityAuditHttpCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG18_DSN';
    }
}
