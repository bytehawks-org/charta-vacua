<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Content\Document;

use ChartaVacua\Content\Document\CanonicalJson;
use ChartaVacua\Content\Document\DocumentHasher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CanonicalJson::class)]
#[CoversClass(DocumentHasher::class)]
final class CanonicalJsonTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function vectors(): iterable
    {
        yield 'literals' => [[null, true, false], '[null,true,false]'];
        yield 'integers' => [[0, -1, 56, 9_007_199_254_740_991], '[0,-1,56,9007199254740991]'];
        yield 'sorted keys' => [['b' => 1, 'a' => 2], '{"a":2,"b":1}'];
        yield 'escapes' => ["a\"b\\c\x08\x09\x0A\x0C\x0D\x01\x1F/\u{7F}\u{2028}é", '"a\\"b\\\\c\\b\\t\\n\\f\\r\\u0001\\u001f/' . "\u{7F}\u{2028}é" . '"'];
        yield 'nested' => [['z' => [['b' => null, 'a' => []]], 'a' => new \stdClass()], '{"a":{},"z":[{"a":[],"b":null}]}'];
        yield 'numeric keys' => [['10' => 'a', '9' => 'b'], '{"10":"a","9":"b"}'];
    }

    #[Test]
    #[DataProvider('vectors')]
    public function encodesPerRfc8785(mixed $value, string $expected): void
    {
        self::assertSame($expected, CanonicalJson::encode($value));
    }

    #[Test]
    public function rfc8785Section323KeyOrder(): void
    {
        $input = ["\u{20AC}" => 'Euro Sign', "\r" => 'Carriage Return', "\u{FB33}" => 'Hebrew Letter Dalet With Dagesh', '1' => 'One', "\u{1F600}" => 'Emoji: Grinning Face', "\u{80}" => 'Control', 'ö' => 'Latin Small Letter O With Diaeresis'];
        $decoded = json_decode(CanonicalJson::encode($input), true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $keys = array_map('strval', array_keys($decoded));
        self::assertSame(["\r", '1', "\u{80}", 'ö', "\u{20AC}", "\u{1F600}", "\u{FB33}"], $keys);
    }

    #[Test]
    public function rfc8785KeyOrderPutsSupplementaryBeforeBmpHighCodePoints(): void
    {
        // UTF-16: U+1F600 is D83D DE00, which sorts before U+FB33 (FB33). UTF-8 byte order would sort it after.
        $out = CanonicalJson::encode(["\u{FB33}" => 1, "\u{1F600}" => 2]);
        self::assertSame("{\"\u{1F600}\":2,\"\u{FB33}\":1}", $out);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function rejected(): iterable
    {
        yield 'float' => [1.5];
        yield 'whole float' => [2.0];
        yield 'big int' => [9_007_199_254_740_992];
        yield 'negative big int' => [-9_007_199_254_740_992];
        yield 'invalid utf8' => ["\xFF"];
        yield 'invalid utf8 key' => [["\xFF" => 1]];
        yield 'object' => [new \DateTimeImmutable('@0')];
    }

    #[Test]
    #[DataProvider('rejected')]
    public function rejectsValuesOutsideTheValueSpace(mixed $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CanonicalJson::encode($value);
    }

    #[Test]
    public function hashIsSha256OfCanonicalForm(): void
    {
        self::assertSame(hash('sha256', '{"a":1}'), CanonicalJson::hash(['a' => 1]));
        self::assertSame('44136fa355b3678a1146ad16f7e8649e94fb4fc21fe77e8310c060f61caaff8a', CanonicalJson::hash(new \stdClass()));
    }

    #[Test]
    public function documentHasherPrintsEmptyAttrsAsObjects(): void
    {
        $doc = ['format' => 'charta.content', 'version' => 1, 'blocks' => [
            ['id' => 'i', 'type' => 'core/quote', 'v' => 1, 'attrs' => [], 'children' => [
                ['id' => 'j', 'type' => 'core/paragraph', 'v' => 1, 'attrs' => [], 'text' => [['t' => 'a', 'marks' => [['type' => 'core/bold', 'attrs' => []]]]]],
            ]],
        ]];
        self::assertSame(
            '{"blocks":[{"attrs":{},"children":[{"attrs":{},"id":"j","text":[{"marks":[{"attrs":{},"type":"core/bold"}],"t":"a"}],"type":"core/paragraph","v":1}],"id":"i","type":"core/quote","v":1}],"format":"charta.content","version":1}',
            DocumentHasher::canonicalize($doc),
        );
    }

    #[Test]
    public function hashIsIndependentOfKeyOrder(): void
    {
        $a = ['format' => 'charta.content', 'version' => 1, 'blocks' => []];
        $b = ['blocks' => [], 'version' => 1, 'format' => 'charta.content'];
        self::assertSame(DocumentHasher::hash($a), DocumentHasher::hash($b));
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', DocumentHasher::hash($a));
    }
}
