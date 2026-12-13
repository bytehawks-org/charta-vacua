<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Kernel\Error;

use ChartaVacua\I18n\I18nErrorCode;
use ChartaVacua\Kernel\Configuration\ConfigErrorCode;
use ChartaVacua\Kernel\Container\ContainerErrorCode;
use ChartaVacua\Kernel\Error\ErrorCode;
use ChartaVacua\Kernel\Json\JsonErrorCode;
use ChartaVacua\Kernel\Lifecycle\LifecycleErrorCode;
use ChartaVacua\Kernel\Lifecycle\StateErrorCode;
use ChartaVacua\Kernel\Module\ManifestErrorCode;
use ChartaVacua\Kernel\Module\ModuleErrorCode;
use ChartaVacua\Kernel\Module\ResolutionCode;
use ChartaVacua\Kernel\Registry\RegistryErrorCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ErrorCodeOwnerTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string<ErrorCode>}>
     */
    public static function enums(): iterable
    {
        foreach ([
            JsonErrorCode::class, ConfigErrorCode::class, ContainerErrorCode::class, LifecycleErrorCode::class,
            StateErrorCode::class, ManifestErrorCode::class, ModuleErrorCode::class, ResolutionCode::class,
            RegistryErrorCode::class, I18nErrorCode::class,
        ] as $class) {
            yield $class => [$class];
        }
    }

    /**
     * @param class-string<ErrorCode> $enum
     */
    #[Test]
    #[DataProvider('enums')]
    public function everyCaseIsOwnedByCore(string $enum): void
    {
        $cases = $enum::cases();
        self::assertNotSame([], $cases);
        foreach ($cases as $case) {
            self::assertSame('charta/core', $case->owner());
        }
    }
}
