<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\I18n;

use ChartaVacua\I18n\LocaleTag;
use ChartaVacua\I18n\MessageKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LocaleTag::class)]
#[CoversClass(MessageKey::class)]
final class LocaleTagTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function valid(): iterable
    {
        yield 'language' => ['en', 'en'];
        yield 'three letters' => ['fil', 'fil'];
        yield 'region' => ['pt-BR', 'pt-BR'];
        yield 'upper input' => ['PT-br', 'pt-BR'];
        yield 'script region' => ['zh-hant-tw', 'zh-Hant-TW'];
        yield 'script' => ['sr-LATN', 'sr-Latn'];
        yield 'numeric region' => ['es-419', 'es-419'];
    }

    #[Test]
    #[DataProvider('valid')]
    public function canonicalizesCase(string $input, string $expected): void
    {
        self::assertSame($expected, LocaleTag::fromString($input)->value);
        self::assertSame($expected, (string) LocaleTag::tryFrom($input));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalid(): iterable
    {
        foreach (['', 'e', 'english', 'en_US', 'en-', '-en', 'en-US-posix', 'de-DE-1996', 'en-u-ca-gregory', 'x-private', 'en-US-', 'zh-TW-Hant', 'es-41', "en\n", 'en-Latn-US-extra-long'] as $tag) {
            yield 'tag ' . var_export($tag, true) => [$tag];
        }
    }

    #[Test]
    #[DataProvider('invalid')]
    public function rejectsUnsupportedTags(string $tag): void
    {
        self::assertNull(LocaleTag::tryFrom($tag));
        $this->expectException(\InvalidArgumentException::class);
        LocaleTag::fromString($tag);
    }

    #[Test]
    public function exposesPartsAndTruncations(): void
    {
        $tag = LocaleTag::fromString('zh-Hant-TW');
        self::assertSame(['zh', 'Hant', 'TW'], [$tag->language, $tag->script, $tag->region]);
        self::assertSame(['zh-Hant', 'zh'], array_map(strval(...), $tag->truncations()));
        self::assertSame(['pt'], array_map(strval(...), LocaleTag::fromString('pt-BR')->truncations()));
        self::assertSame(['zh'], array_map(strval(...), LocaleTag::fromString('zh-Hant')->truncations()));
        self::assertSame([], LocaleTag::fromString('en')->truncations());
    }

    #[Test]
    public function messageKeySyntax(): void
    {
        foreach (['core.cli.info.enabled', 'a1.b_2.label.c', 'core.http.error.not_found', 'blog.ui.warning.x'] as $key) {
            self::assertNotNull(MessageKey::tryFrom($key), $key);
        }
        foreach (['', 'A', 'a.', '.a', 'a..b', 'a-b', 'a b', "a\n", 'a.b.c', 'a.b.note.c', 'a.b.label.', 'a.b.label.c.d', 'a.b.error.C', 'a.b.label.c-d', str_repeat('a', 129)] as $key) {
            self::assertNull(MessageKey::tryFrom($key), $key);
        }
        self::assertNotNull(MessageKey::tryFrom('a.b.label.' . str_repeat('a', 118)));
        self::assertNull(MessageKey::tryFrom('a.b.label.' . str_repeat('a', 119)));
        self::assertSame('x.y.label.z', (string) new MessageKey('x.y.label.z'));
        $this->expectException(\InvalidArgumentException::class);
        new MessageKey('Bad');
    }
}
