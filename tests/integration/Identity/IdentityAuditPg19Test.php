<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Identity;

use ChartaVacua\Tests\Fixtures\Identity\IdentityAuditCases;

require_once __DIR__ . '/../../fixtures/identity/IdentityAuditCases.php';

/** The identity audit on PostgreSQL 19. */
final class IdentityAuditPg19Test extends IdentityAuditCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG19_DSN';
    }
}
