<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Kernel\Error;

use ChartaVacua\Kernel\Configuration\ConfigErrorCode;
use ChartaVacua\Kernel\Configuration\InvalidConfiguration;
use ChartaVacua\Kernel\Container\ContainerErrorCode;
use ChartaVacua\Kernel\Error\ErrorCode;
use ChartaVacua\Kernel\Error\KernelException;
use ChartaVacua\Kernel\Json\InvalidJson;
use ChartaVacua\Kernel\Json\JsonErrorCode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(KernelException::class)]
#[CoversClass(InvalidJson::class)]
#[CoversClass(InvalidConfiguration::class)]
final class KernelExceptionTest extends TestCase
{
    #[Test]
    public function baseExposesCodeContextAndPrevious(): void
    {
        $previous = new \LogicException('inner');
        $e = new class (JsonErrorCode::Syntax, 'msg', ['k' => 1], $previous) extends KernelException {};

        self::assertSame(JsonErrorCode::Syntax, $e->errorCode());
        self::assertSame(['k' => 1], $e->context());
        self::assertSame($previous, $e->getPrevious());
        self::assertSame('msg', $e->getMessage());
    }

    #[Test]
    public function invalidJsonKeepsPublicPropertiesAndExposesCode(): void
    {
        $e = new InvalidJson(JsonErrorCode::DuplicateKey, 'a.json', 'Duplicate key', 3);

        self::assertSame(JsonErrorCode::DuplicateKey, $e->errorCode);
        self::assertSame(JsonErrorCode::DuplicateKey, $e->errorCode());
        self::assertSame('Duplicate key in a.json at line 3.', $e->getMessage());
        self::assertSame([], $e->context());
    }

    #[Test]
    public function invalidConfigurationUsesAggregateCodeAndCount(): void
    {
        $e = new InvalidConfiguration([]);

        self::assertSame(ConfigErrorCode::Invalid, $e->errorCode());
        self::assertSame(['violations' => 0], $e->context());
        self::assertSame([], $e->violations);
    }

    #[Test]
    public function codeEnumsHaveNamespacedValues(): void
    {
        /** @var list<ErrorCode> $all */
        $all = [...JsonErrorCode::cases(), ...ConfigErrorCode::cases(), ...ContainerErrorCode::cases()];
        foreach ($all as $case) {
            self::assertMatchesRegularExpression('/^kernel(\.[a-z0-9_]+)+$/', (string) $case->value);
        }
    }
}
