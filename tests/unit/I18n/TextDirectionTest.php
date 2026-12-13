<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\I18n;

use ChartaVacua\I18n\LocaleTag;
use ChartaVacua\I18n\TextDirection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(TextDirection::class)]
final class TextDirectionTest extends TestCase
{
    /**
     * @return iterable<string, array{string, TextDirection}>
     */
    public static function tags(): iterable
    {
        foreach (['ar', 'he', 'fa', 'ur', 'ps', 'yi', 'dv', 'ckb', 'sd', 'ug', 'syr', 'ar-EG', 'he-IL', 'fa-IR'] as $tag) {
            yield $tag => [$tag, TextDirection::Rtl];
        }
        foreach (['en', 'it', 'pt-BR', 'zh-Hant-TW', 'ja', 'ko', 'az', 'pa', 'ks'] as $tag) {
            yield $tag => [$tag, TextDirection::Ltr];
        }
        foreach (['Arab', 'Hebr', 'Thaa', 'Syrc', 'Nkoo', 'Adlm', 'Rohg'] as $script) {
            yield 'ff-' . $script => ['ff-' . $script, TextDirection::Rtl];
        }
        yield 'az-Arab' => ['az-Arab', TextDirection::Rtl];
        yield 'pa-Arab' => ['pa-Arab', TextDirection::Rtl];
        yield 'explicit Latin script beats rtl language' => ['ar-Latn', TextDirection::Ltr];
        yield 'sd-Deva' => ['sd-Deva', TextDirection::Ltr];
        yield 'yi-Latn' => ['yi-Latn', TextDirection::Ltr];
    }

    #[Test]
    #[DataProvider('tags')]
    public function resolvesTheDirection(string $tag, TextDirection $expected): void
    {
        self::assertSame($expected, TextDirection::forLocale(LocaleTag::fromString($tag)));
    }
}
