<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Content\Document;

require_once __DIR__ . '/../../../fixtures/content/DocumentTestCase.php';

use ChartaVacua\Content\Document\DocumentHasher;
use ChartaVacua\Content\Document\DocumentNormalizer;
use ChartaVacua\Content\Document\DocumentValidator;
use ChartaVacua\Content\Document\TypeRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

#[CoversClass(DocumentNormalizer::class)]
final class DocumentNormalizerTest extends DocumentTestCase
{
    private function normalizer(): DocumentNormalizer
    {
        return new DocumentNormalizer(TypeRegistry::core());
    }

    #[Test]
    public function textBecomesNfc(): void
    {
        $decomposed = "e\u{0301}"; // e + combining acute
        $doc = self::doc([self::paragraph(self::ID1, [['t' => $decomposed]])]);
        $out = $this->normalizer()->normalize($doc);
        self::assertSame("\u{00E9}", self::at($out, 'blocks', 0, 'text', 0, 't'));
        self::assertSame($decomposed, self::at($doc, 'blocks', 0, 'text', 0, 't'), 'input is not modified');
    }

    #[Test]
    public function marksAreSortedByTypeThenAttrs(): void
    {
        $marks = [
            ['type' => 'core/lang', 'attrs' => ['tag' => 'it']],
            ['type' => 'core/link', 'attrs' => ['href' => 'https://example.com/b']],
            ['type' => 'core/italic'],
            ['type' => 'core/bold'],
            ['type' => 'acme/glow', 'attrs' => ['power' => 2]],
        ];
        $doc = self::doc([self::paragraph(self::ID1, [['t' => 'a', 'marks' => $marks]])]);
        $out = $this->normalizer()->normalize($doc);
        $sorted = self::at($out, 'blocks', 0, 'text', 0, 'marks');
        self::assertIsArray($sorted);
        $types = array_column($sorted, 'type');
        self::assertSame(['acme/glow', 'core/bold', 'core/italic', 'core/lang', 'core/link'], $types);
    }

    #[Test]
    public function differentMarkOrderGivesSameHash(): void
    {
        $a = self::doc([self::paragraph(self::ID1, [['t' => 'a', 'marks' => [['type' => 'core/bold'], ['type' => 'core/italic']]]])]);
        $b = self::doc([self::paragraph(self::ID1, [['t' => 'a', 'marks' => [['type' => 'core/italic'], ['type' => 'core/bold']]]])]);
        $n = $this->normalizer();
        self::assertNotSame(DocumentHasher::hash($a), DocumentHasher::hash($b));
        self::assertSame(DocumentHasher::hash($n->normalize($a)), DocumentHasher::hash($n->normalize($b)));
    }

    #[Test]
    public function nothingElseChanges(): void
    {
        $doc = self::fixture('valid/rich');
        $out = $this->normalizer()->normalize($doc);
        // The fixture is already normalized except mark order (bold before link is sorted already).
        self::assertSame($doc, $out);
    }

    #[Test]
    public function unknownBlocksAreUntouched(): void
    {
        $doc = self::fixture('valid/unknown');
        $unknown = self::at($doc, 'blocks', 0);
        self::assertIsArray($unknown);
        $unknown['children'] = [self::paragraph(self::ID2, [['t' => "e\u{0301}"]])];
        $unknown['text'] = [['t' => "e\u{0301}", 'marks' => [['type' => 'z/a'], ['type' => 'a/z']]]];
        $doc = self::doc([$unknown]);
        $out = $this->normalizer()->normalize($doc);
        self::assertSame($unknown, self::at($out, 'blocks', 0));
    }

    #[Test]
    public function unknownBlockRoundTripKeepsHashAndValidity(): void
    {
        $doc = self::fixture('valid/unknown');
        $out = $this->normalizer()->normalize($doc);
        self::assertSame(DocumentHasher::hash($doc), DocumentHasher::hash($out));
        self::assertTrue((new DocumentValidator(TypeRegistry::core()))->validate($out)->isValid());
        // Load, save, load: the JSON round trip also keeps the hash.
        $again = json_decode(json_encode($out, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($again);
        self::assertSame(DocumentHasher::hash($out), DocumentHasher::hash($again));
    }

    #[Test]
    public function nestedKnownBlocksAreNormalized(): void
    {
        $quote = ['id' => self::ID1, 'type' => 'core/quote', 'v' => 1, 'attrs' => [], 'children' => [self::paragraph(self::ID2, [['t' => "e\u{0301}"]])]];
        $out = $this->normalizer()->normalize(self::doc([$quote]));
        self::assertSame("\u{00E9}", self::at($out, 'blocks', 0, 'children', 0, 'text', 0, 't'));
    }

    #[Test]
    public function normalizationIsIdempotent(): void
    {
        $doc = self::doc([self::paragraph(self::ID1, [['t' => "e\u{0301}", 'marks' => [['type' => 'core/italic'], ['type' => 'core/bold']]]])]);
        $once = $this->normalizer()->normalize($doc);
        self::assertSame($once, $this->normalizer()->normalize($once));
    }
}
