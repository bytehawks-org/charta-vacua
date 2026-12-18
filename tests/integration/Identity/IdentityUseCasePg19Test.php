<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Identity;

use ChartaVacua\Tests\Fixtures\Identity\IdentityUseCaseCases;

require_once __DIR__ . '/../../fixtures/identity/IdentityUseCaseCases.php';

/** The identity UseCase tests on PostgreSQL 19. */
final class IdentityUseCasePg19Test extends IdentityUseCaseCases
{
    protected static function dsnVariable(): string
    {
        return 'CHARTA_TEST_PG19_DSN';
    }
}
