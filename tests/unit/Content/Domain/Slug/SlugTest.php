<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Content\Domain\Slug;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Content\Domain\Slug\Slug;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Slug::class)]
final class SlugTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function validSlugs(): iterable
    {
        yield 'ascii' => ['hello-world'];
        yield 'single word' => ['hello'];
        yield 'digits' => ['2026-12-13'];
        yield 'accented NFC' => ['città-di-roma'];
        yield 'cyrillic' => ['привет-мир'];
        yield 'han' => ['你好世界'];
        yield 'combining mark in a letter group' => ["\u{0915}\u{093F}\u{0924}\u{093E}\u{092C}"]; // Devanagari, marks (Mc/Mn)
        yield 'max length' => [str_repeat('a', 200)];
    }

    #[Test]
    #[DataProvider('validSlugs')]
    public function acceptsAValidSlug(string $slug): void
    {
        self::assertSame($slug, Slug::fromString($slug)->value);
        self::assertSame($slug, (string) Slug::tryFrom($slug));
    }

    /**
     * @return iterable<string, array{string, ContentErrorCode}>
     */
    public static function invalidSlugs(): iterable
    {
        yield 'empty' => ['', ContentErrorCode::SlugEmpty];
        yield 'too long' => [str_repeat('a', 201), ContentErrorCode::SlugTooLong];
        yield 'too long in bytes' => [str_repeat('è', 101), ContentErrorCode::SlugTooLong]; // 202 bytes, 101 characters
        yield 'uppercase' => ['Hello', ContentErrorCode::SlugInvalid];
        yield 'uppercase non-ascii' => ['Città', ContentErrorCode::SlugInvalid];
        yield 'space' => ['hello world', ContentErrorCode::SlugInvalid];
        yield 'underscore' => ['hello_world', ContentErrorCode::SlugInvalid];
        yield 'slash' => ['a/b', ContentErrorCode::SlugInvalid];
        yield 'dot' => ['a.b', ContentErrorCode::SlugInvalid];
        yield 'leading hyphen' => ['-a', ContentErrorCode::SlugInvalid];
        yield 'trailing hyphen' => ['a-', ContentErrorCode::SlugInvalid];
        yield 'double hyphen' => ['a--b', ContentErrorCode::SlugInvalid];
        yield 'only hyphen' => ['-', ContentErrorCode::SlugInvalid];
        yield 'decomposed (not NFC)' => ["cittA\u{0300}", ContentErrorCode::SlugInvalid];
        yield 'decomposed lowercase (not NFC)' => ["a\u{0300}", ContentErrorCode::SlugInvalid];
        yield 'invalid UTF-8' => ["a\xFFb", ContentErrorCode::SlugInvalid];
        yield 'control character' => ["a\u{0000}b", ContentErrorCode::SlugInvalid];
        yield 'emoji' => ['a😀b', ContentErrorCode::SlugInvalid];
        yield 'new line at the end' => ["abc\n", ContentErrorCode::SlugInvalid];
    }

    #[Test]
    #[DataProvider('invalidSlugs')]
    public function rejectsAnInvalidSlugWithoutCorrectingIt(string $slug, ContentErrorCode $code): void
    {
        try {
            Slug::fromString($slug);
            self::fail('Expected ContentException.');
        } catch (ContentException $e) {
            self::assertSame($code, $e->contentCode);
        }
        self::assertNull(Slug::tryFrom($slug));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function titles(): iterable
    {
        yield 'plain' => ['Hello World', 'hello-world'];
        yield 'punctuation' => ['  Hello,   World!  ', 'hello-world'];
        yield 'hyphens and symbols' => ['A -- B & C', 'a-b-c'];
        yield 'digits' => ['Release 2.0 notes', 'release-2-0-notes'];
        yield 'accents kept' => ['Città di Roma', 'città-di-roma'];
        yield 'decomposed input becomes NFC' => ["Citta\u{0300} di Roma", 'città-di-roma'];
        yield 'cyrillic' => ['Привет, Мир', 'привет-мир'];
        yield 'han' => ['你好，世界', '你好-世界'];
        yield 'german sharp s' => ['Straße', 'straße'];
        yield 'turkish dotted capital' => ['İstanbul', "i\u{0307}stanbul"];
    }

    #[Test]
    #[DataProvider('titles')]
    public function derivesASlugFromATitle(string $title, string $expected): void
    {
        $slug = Slug::fromTitle($title);

        self::assertSame($expected, $slug->value);
        self::assertSame($slug->value, Slug::fromString($slug->value)->value, 'A derived slug is always a valid slug.');
    }

    #[Test]
    public function cutsALongTitleAtACharacterBoundaryWithinTwoHundredBytes(): void
    {
        $slug = Slug::fromTitle(str_repeat('è', 150));

        self::assertSame(200, strlen($slug->value));
        self::assertSame(100, mb_strlen($slug->value));
    }

    #[Test]
    public function doesNotEndAFilledSlugWithAHyphen(): void
    {
        $slug = Slug::fromTitle(str_repeat('a', 199) . ' b');

        self::assertSame(str_repeat('a', 199), $slug->value);
    }

    #[Test]
    public function aTitleWithoutLettersOrDigitsGivesAnEmptySlugError(): void
    {
        foreach (['', '   ', '!!!', '---', '😀'] as $title) {
            try {
                Slug::fromTitle($title);
                self::fail('Expected ContentException for "' . $title . '".');
            } catch (ContentException $e) {
                self::assertSame(ContentErrorCode::SlugEmpty, $e->contentCode);
            }
        }
    }

    #[Test]
    public function aTitleThatIsNotUtf8IsInvalid(): void
    {
        $this->expectException(ContentException::class);

        Slug::fromTitle("bad \xFF title");
    }

    #[Test]
    public function equalsComparesTheValue(): void
    {
        self::assertTrue(Slug::fromString('a-b')->equals(Slug::fromTitle('A B')));
        self::assertFalse(Slug::fromString('a-b')->equals(Slug::fromString('a-c')));
    }
}
