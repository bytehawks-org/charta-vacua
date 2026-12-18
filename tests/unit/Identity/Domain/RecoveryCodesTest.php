<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity\Domain;

use ChartaVacua\Identity\Domain\Mfa\RecoveryCodes;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RecoveryCodes::class)]
final class RecoveryCodesTest extends TestCase
{
    #[Test]
    public function tenDistinctCodesOfTenUnambiguousCharactersAreGenerated(): void
    {
        $codes = RecoveryCodes::generate();

        self::assertCount(10, $codes);
        self::assertCount(10, array_unique($codes));
        foreach ($codes as $code) {
            self::assertMatchesRegularExpression('/\A[abcdefghijkmnpqrstuvwxyz23456789]{10}\z/D', $code);
            self::assertDoesNotMatchRegularExpression('/[0o1l]/', $code);
        }
        self::assertNotSame($codes, RecoveryCodes::generate());
    }

    #[Test]
    public function theAlphabetHasThirtyTwoCharactersWithoutLookAlikes(): void
    {
        self::assertCount(32, array_unique(str_split(RecoveryCodes::ALPHABET)));
        foreach (['0', 'o', '1', 'l'] as $bad) {
            self::assertStringNotContainsString($bad, RecoveryCodes::ALPHABET);
        }
    }

    #[Test]
    public function aCodeIsShownInTwoGroupsOfFive(): void
    {
        self::assertSame('abcde-23456', RecoveryCodes::format('abcde23456'));
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function inputs(): iterable
    {
        yield 'as shown' => ['abcde-23456', 'abcde23456'];
        yield 'without dash' => ['abcde23456', 'abcde23456'];
        yield 'upper case' => ['ABCDE-23456', 'abcde23456'];
        yield 'spaces' => ["  abcde 23456\n", 'abcde23456'];
        yield 'dash and spaces' => ['abcde - 23456', 'abcde23456'];
        yield 'look-alike zero' => ['abcde-23450', null];
        yield 'look-alike l' => ['abcde-2345l', null];
        yield 'too short' => ['abcde-2345', null];
        yield 'too long' => ['abcde-234567', null];
        yield 'empty' => ['', null];
        yield 'huge' => [str_repeat('a', 1000), null];
        yield 'unicode' => ['abcdé-23456', null];
    }

    #[Test]
    #[DataProvider('inputs')]
    public function inputIsNormalizedOrRejected(string $input, ?string $expected): void
    {
        self::assertSame($expected, RecoveryCodes::normalize($input));
    }
}
