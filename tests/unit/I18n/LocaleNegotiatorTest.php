<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\I18n;

use ChartaVacua\I18n\LocaleNegotiator;
use ChartaVacua\I18n\LocaleTag;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LocaleNegotiator::class)]
final class LocaleNegotiatorTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function headers(): iterable
    {
        yield 'exact' => ['it', 'it'];
        yield 'region falls to language' => ['pt-BR', 'pt'];
        yield 'supported region, request language only' => ['en-GB', 'en'];
        yield 'q-values order' => ['de;q=0.9, it;q=0.8, en;q=0.1', 'it'];
        yield 'highest q wins over position' => ['en;q=0.2, it;q=0.9', 'it'];
        yield 'equal q keeps header order' => ['it, pt', 'it'];
        yield 'q=0 is skipped' => ['it;q=0, pt;q=0.1', 'pt'];
        yield 'unsupported then wildcard gives default' => ['de, *;q=0.1', 'en'];
        yield 'wildcard alone' => ['*', 'en'];
        yield 'case insensitive' => ['PT-br', 'pt'];
        yield 'no match gives default' => ['de, fr', 'en'];
        yield 'empty' => ['', 'en'];
        yield 'garbage' => ['!!!;;;,,,q=', 'en'];
        yield 'bad q skips entry' => ['it;q=abc, pt', 'pt'];
        yield 'q out of range skips entry' => ['it;q=7, pt', 'pt'];
        yield 'extra parameter skips entry' => ['it;q=1;x=y, pt', 'pt'];
        yield 'invalid tag skips entry' => ['xx_yy-zzzzzz, pt', 'pt'];
        yield 'oversized header' => [str_repeat('de,', 200) . 'it', 'en'];
        yield 'header at the limit still works' => [str_repeat(' ', 500) . 'it', 'it'];
    }

    #[Test]
    #[DataProvider('headers')]
    public function negotiates(string $header, string $expected): void
    {
        $supported = [LocaleTag::fromString('en'), LocaleTag::fromString('it'), LocaleTag::fromString('pt')];

        $result = LocaleNegotiator::fromAcceptLanguage($header, $supported, LocaleTag::fromString('en'));

        self::assertSame($expected, $result->value);
    }

    #[Test]
    public function returnsTheDefaultForAnEmptySupportedList(): void
    {
        self::assertSame('it', LocaleNegotiator::fromAcceptLanguage('en', [], LocaleTag::fromString('it'))->value);
    }

    #[Test]
    public function capsTheNumberOfEntries(): void
    {
        // The matching entry is after the cap: it is never read.
        $header = str_repeat('de,', LocaleNegotiator::MAX_ENTRIES) . 'it';

        $result = LocaleNegotiator::fromAcceptLanguage($header, [LocaleTag::fromString('en'), LocaleTag::fromString('it')], LocaleTag::fromString('en'));

        self::assertSame('en', $result->value);
    }

    #[Test]
    public function supportedRegionMatchesItsExactRequest(): void
    {
        $supported = [LocaleTag::fromString('en'), LocaleTag::fromString('pt-BR')];

        self::assertSame('pt-BR', LocaleNegotiator::fromAcceptLanguage('pt-BR', $supported, LocaleTag::fromString('en'))->value);
    }
}
