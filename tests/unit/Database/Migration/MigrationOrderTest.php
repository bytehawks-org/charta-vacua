<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Database\Migration;

use ChartaVacua\Database\Migration\MigrationModule;
use ChartaVacua\Database\Migration\MigrationOrder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(MigrationOrder::class)]
final class MigrationOrderTest extends TestCase
{
    /**
     * @param list<MigrationModule> $modules
     *
     * @return list<string>
     */
    private static function ids(array $modules): array
    {
        return array_map(static fn(MigrationModule $m): string => $m->id, MigrationOrder::sort($modules));
    }

    #[Test]
    public function coreComesFirstThenIdAscending(): void
    {
        $ids = self::ids([new MigrationModule('acme/z', '/z'), new MigrationModule('charta/core', '/c'), new MigrationModule('acme/a', '/a')]);

        self::assertSame(['charta/core', 'acme/a', 'acme/z'], $ids);
    }

    #[Test]
    public function dependenciesComeBeforeDependents(): void
    {
        $ids = self::ids([
            new MigrationModule('acme/a', '/a', ['acme/c']),
            new MigrationModule('acme/c', '/c', ['acme/z']),
            new MigrationModule('acme/z', '/z'),
        ]);

        self::assertSame(['acme/z', 'acme/c', 'acme/a'], $ids);
    }

    #[Test]
    public function aRequirementOutsideTheListIsIgnoredAndTheOrderIsStable(): void
    {
        $a = [new MigrationModule('acme/b', '/b', ['acme/missing']), new MigrationModule('acme/a', '/a')];

        self::assertSame(['acme/a', 'acme/b'], self::ids($a));
        self::assertSame(['acme/a', 'acme/b'], self::ids(array_reverse($a)));
    }

    #[Test]
    public function aCycleIsStillOrderedByIdInsteadOfLooping(): void
    {
        $ids = self::ids([new MigrationModule('acme/b', '/b', ['acme/a']), new MigrationModule('acme/a', '/a', ['acme/b'])]);

        self::assertSame(['acme/a', 'acme/b'], $ids);
    }
}
