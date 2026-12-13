<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Database;

use ChartaVacua\Database\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Uuid::class)]
final class UuidTest extends TestCase
{
    #[Test]
    public function generatesCanonicalLowercaseVersion7(): void
    {
        $uuid = Uuid::generate();

        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', (string) $uuid);
    }

    #[Test]
    public function generatedValuesAreUniqueAndTimeOrdered(): void
    {
        $first = Uuid::generate();
        usleep(2000);
        $second = Uuid::generate();

        self::assertFalse($first->equals($second));
        self::assertLessThan(0, strcmp($first->toString(), $second->toString()));
    }

    #[Test]
    public function parsesAndComparesByValue(): void
    {
        $text = '0190a1b2-c3d4-7e5f-8a6b-7c8d9e0f1a2b';

        self::assertTrue(Uuid::parse($text)->equals(Uuid::parse($text)));
        self::assertSame($text, (string) Uuid::parse($text));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalid(): iterable
    {
        yield 'uppercase' => ['0190A1B2-C3D4-7E5F-8A6B-7C8D9E0F1A2B'];
        yield 'compact' => ['0190a1b2c3d47e5f8a6b7c8d9e0f1a2b'];
        yield 'braces' => ['{0190a1b2-c3d4-7e5f-8a6b-7c8d9e0f1a2b}'];
        yield 'urn' => ['urn:uuid:0190a1b2-c3d4-7e5f-8a6b-7c8d9e0f1a2b'];
        yield 'short' => ['0190a1b2-c3d4-7e5f-8a6b-7c8d9e0f1a2'];
        yield 'non hex' => ['0190a1b2-c3d4-7e5f-8a6b-7c8d9e0f1a2g'];
        yield 'trailing newline' => ["0190a1b2-c3d4-7e5f-8a6b-7c8d9e0f1a2b\n"];
        yield 'empty' => [''];
    }

    #[Test]
    #[DataProvider('invalid')]
    public function rejectsNonCanonicalText(string $text): void
    {
        self::assertNull(Uuid::tryParse($text));
        $this->expectException(\InvalidArgumentException::class);
        Uuid::parse($text);
    }
}
