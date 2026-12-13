<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\I18n;

use ChartaVacua\I18n\LocaleChain;
use ChartaVacua\I18n\LocaleTag;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LocaleChain::class)]
final class LocaleChainTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function chains(): iterable
    {
        yield 'region to language, default en' => ['pt-BR', 'en', ['pt-BR', 'pt', 'en']];
        yield 'script and region' => ['zh-Hant-TW', 'it', ['zh-Hant-TW', 'zh-Hant', 'zh', 'it', 'en']];
        yield 'requested equals default' => ['it-IT', 'it-IT', ['it-IT', 'it', 'en']];
        yield 'requested is en' => ['en', 'it', ['en', 'it']];
        yield 'requested en, default en' => ['en', 'en', ['en']];
        yield 'default shares the language' => ['it-IT', 'it', ['it-IT', 'it', 'en']];
        yield 'default with region' => ['fr', 'pt-BR', ['fr', 'pt-BR', 'pt', 'en']];
        yield 'en-GB then default en' => ['en-GB', 'en', ['en-GB', 'en']];
    }

    /**
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('chains')]
    public function buildsTheChain(string $requested, string $default, array $expected): void
    {
        $chain = LocaleChain::for(LocaleTag::fromString($requested), LocaleTag::fromString($default));

        self::assertSame($expected, array_map(static fn(LocaleTag $t): string => $t->value, $chain));
    }
}
