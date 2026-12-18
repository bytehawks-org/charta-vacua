<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity\Infrastructure;

use ChartaVacua\Identity\Domain\User\UserId;
use ChartaVacua\Identity\Infrastructure\Persistence\PgRoleRepository;
use ChartaVacua\Tests\Fixtures\Database\RecordingConnection;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../fixtures/database/RecordingConnection.php';

final class PgRoleRepositoryTest extends TestCase
{
    #[Test]
    public function rolesOfManyRunsOneQueryWithBoundIdsAndFillsEmptyUsers(): void
    {
        $a = UserId::generate();
        $b = UserId::generate();
        $connection = new RecordingConnection([['user_id' => $a->toString(), 'role_key' => 'admin'], ['user_id' => $a->toString(), 'role_key' => 'editor']]);

        $roles = (new PgRoleRepository($connection))->rolesOfMany([$a, $b]);

        self::assertSame([$a->toString() => ['admin', 'editor'], $b->toString() => []], $roles);
        self::assertCount(1, $connection->statements);
        self::assertSame(['u0' => $a->toString(), 'u1' => $b->toString()], $connection->statements[0]['params']);
        self::assertStringNotContainsString($a->toString(), $connection->statements[0]['sql']);
    }

    #[Test]
    public function rolesOfManyWithNoUsersRunsNoQuery(): void
    {
        $connection = new RecordingConnection();

        self::assertSame([], (new PgRoleRepository($connection))->rolesOfMany([]));
        self::assertSame([], $connection->statements);
    }
}
