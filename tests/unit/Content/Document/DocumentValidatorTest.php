<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Content\Document;

require_once __DIR__ . '/../../../fixtures/content/DocumentTestCase.php';

use ChartaVacua\Content\Document\BlockType;
use ChartaVacua\Content\Document\DocumentValidator;
use ChartaVacua\Content\Document\DocumentViolationCode as C;
use ChartaVacua\Content\Document\TypeRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

#[CoversClass(DocumentValidator::class)]
#[CoversClass(TypeRegistry::class)]
#[CoversClass(\ChartaVacua\Content\Document\UrlPolicy::class)]
final class DocumentValidatorTest extends DocumentTestCase
{
    private function validator(int $size = DocumentValidator::MAX_SIZE_BYTES, int $blocks = DocumentValidator::MAX_BLOCKS, int $depth = DocumentValidator::MAX_DEPTH, int $spans = DocumentValidator::MAX_SPANS): DocumentValidator
    {
        return new DocumentValidator(TypeRegistry::core(), $size, $blocks, $depth, $spans);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validFixtures(): iterable
    {
        yield 'minimal' => ['valid/minimal'];
        yield 'rich' => ['valid/rich'];
        yield 'unknown' => ['valid/unknown'];
    }

    #[Test]
    #[DataProvider('validFixtures')]
    public function validFixtureHasNoViolations(string $name): void
    {
        $result = $this->validator()->validate(self::fixture($name));
        self::assertSame([], self::summary($result));
        self::assertTrue($result->isValid());
    }

    /**
     * @return iterable<string, array{string, C, string}>
     */
    public static function invalidFixtures(): iterable
    {
        yield 'javascript link' => ['invalid/javascript-link', C::MarkUnsafeUrl, '/blocks/0/text/0/marks/0/attrs'];
        yield 'duplicate id' => ['invalid/duplicate-id', C::BlockDuplicateId, '/blocks/1/id'];
        yield 'heading level 1' => ['invalid/heading-level', C::BlockInvalidAttribute, '/blocks/0/attrs/level'];
        yield 'unknown top key' => ['invalid/unknown-top-key', C::EnvelopeUnknownKey, '/locale'];
        yield 'float' => ['invalid/float', C::NumberFloat, '/blocks/0/attrs/level'];
    }

    #[Test]
    #[DataProvider('invalidFixtures')]
    public function invalidFixtureReportsCode(string $name, C $code, string $pointer): void
    {
        $this->assertViolation($this->validator()->validate(self::fixture($name)), $code, $pointer);
    }

    #[Test]
    public function unknownTypesAreReportedAsInfoNotViolations(): void
    {
        $result = $this->validator()->validate(self::fixture('valid/unknown'));
        self::assertTrue($result->isValid());
        $found = array_map(static fn($n): string => $n->kind . ':' . $n->type . '@' . $n->pointer, $result->unknownTypes);
        self::assertSame(['block:acme/gallery@/blocks/0', 'mark:acme/glow@/blocks/1/text/0/marks/0'], $found);
    }

    /**
     * @return iterable<string, array{mixed, C, string}>
     */
    public static function envelopeCases(): iterable
    {
        yield 'not array' => ['x', C::EnvelopeNotObject, ''];
        yield 'list' => [[1], C::EnvelopeNotObject, ''];
        yield 'wrong format' => [['format' => 'charta.layout', 'version' => 1, 'blocks' => []], C::EnvelopeFormat, '/format'];
        yield 'missing format' => [['version' => 1, 'blocks' => []], C::EnvelopeFormat, '/format'];
        yield 'wrong version' => [['format' => 'charta.content', 'version' => 2, 'blocks' => []], C::EnvelopeVersion, '/version'];
        yield 'string version' => [['format' => 'charta.content', 'version' => '1', 'blocks' => []], C::EnvelopeVersion, '/version'];
        yield 'blocks object' => [['format' => 'charta.content', 'version' => 1, 'blocks' => ['a' => 1]], C::EnvelopeBlocks, '/blocks'];
        yield 'blocks missing' => [['format' => 'charta.content', 'version' => 1], C::EnvelopeBlocks, '/blocks'];
    }

    #[Test]
    #[DataProvider('envelopeCases')]
    public function envelopeRules(mixed $document, C $code, string $pointer): void
    {
        $this->assertViolation($this->validator()->validate($document), $code, $pointer);
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>|list<string>, C, string}>
     */
    public static function blockCases(): iterable
    {
        $p = self::paragraph(self::ID1);
        yield 'not object' => [['x'], C::BlockNotObject, '/blocks/0'];
        yield 'bad id' => [array_replace($p, ['id' => 'nope']), C::BlockInvalidId, '/blocks/0/id'];
        yield 'uppercase id' => [array_replace($p, ['id' => strtoupper(self::ID1)]), C::BlockInvalidId, '/blocks/0/id'];
        yield 'nil uuid' => [array_replace($p, ['id' => '00000000-0000-0000-0000-000000000000']), C::BlockInvalidId, '/blocks/0/id'];
        yield 'missing id' => [array_diff_key($p, ['id' => 1]), C::BlockInvalidId, '/blocks/0/id'];
        yield 'bad type syntax' => [array_replace($p, ['type' => 'Paragraph']), C::BlockInvalidType, '/blocks/0/type'];
        yield 'bad v' => [array_replace($p, ['v' => 0]), C::BlockInvalidVersion, '/blocks/0/v'];
        yield 'unsupported v' => [array_replace($p, ['v' => 2]), C::BlockUnsupportedVersion, '/blocks/0/v'];
        yield 'unknown key' => [array_replace($p, ['extra' => 1]), C::BlockUnknownKey, '/blocks/0/extra'];
        yield 'attrs list' => [array_replace($p, ['attrs' => [1]]), C::BlockAttrsNotObject, '/blocks/0/attrs'];
        yield 'unknown attribute' => [array_replace($p, ['attrs' => ['foo' => 1]]), C::BlockUnknownAttribute, '/blocks/0/attrs/foo'];
        yield 'missing attribute' => [['id' => self::ID1, 'type' => 'core/heading', 'v' => 1, 'attrs' => [], 'text' => []], C::BlockMissingAttribute, '/blocks/0/attrs'];
        yield 'heading level 7' => [['id' => self::ID1, 'type' => 'core/heading', 'v' => 1, 'attrs' => ['level' => 7], 'text' => []], C::BlockInvalidAttribute, '/blocks/0/attrs/level'];
        yield 'list ordered type' => [['id' => self::ID1, 'type' => 'core/list', 'v' => 1, 'attrs' => ['ordered' => 'yes'], 'children' => []], C::BlockInvalidAttribute, '/blocks/0/attrs/ordered'];
        yield 'code language' => [['id' => self::ID1, 'type' => 'core/code', 'v' => 1, 'attrs' => ['language' => 'PHP!'], 'text' => []], C::BlockInvalidAttribute, '/blocks/0/attrs/language'];
        yield 'missing text' => [array_diff_key($p, ['text' => 1]), C::BlockMissingText, '/blocks/0/text'];
        yield 'text not allowed' => [['id' => self::ID1, 'type' => 'core/list', 'v' => 1, 'attrs' => [], 'text' => [], 'children' => []], C::BlockTextNotAllowed, '/blocks/0/text'];
        yield 'children not allowed' => [array_replace($p, ['children' => []]), C::BlockChildrenNotAllowed, '/blocks/0/children'];
        yield 'missing children' => [['id' => self::ID1, 'type' => 'core/quote', 'v' => 1, 'attrs' => []], C::BlockMissingChildren, '/blocks/0/children'];
        yield 'child not allowed in list' => [['id' => self::ID1, 'type' => 'core/list', 'v' => 1, 'attrs' => [], 'children' => [self::paragraph(self::ID2)]], C::BlockChildNotAllowed, '/blocks/0/children/0/type'];
        yield 'child not allowed in quote' => [['id' => self::ID1, 'type' => 'core/quote', 'v' => 1, 'attrs' => [], 'children' => [['id' => self::ID2, 'type' => 'core/heading', 'v' => 1, 'attrs' => ['level' => 2], 'text' => []]]], C::BlockChildNotAllowed, '/blocks/0/children/0/type'];
    }

    /**
     * @param array<array-key, mixed> $block
     */
    #[Test]
    #[DataProvider('blockCases')]
    public function blockRules(array $block, C $code, string $pointer): void
    {
        $this->assertViolation($this->validator()->validate(self::doc([$block])), $code, $pointer);
    }

    /**
     * @return iterable<string, array{list<mixed>, C, string}>
     */
    public static function spanCases(): iterable
    {
        yield 'span not object' => [['x'], C::SpanNotObject, '/blocks/0/text/0'];
        yield 'both t and node' => [[['t' => 'a', 'node' => 'core/hard-break']], C::SpanInvalid, '/blocks/0/text/0'];
        yield 'neither' => [[[]], C::SpanInvalid, '/blocks/0/text/0'];
        yield 't not string' => [[['t' => 1]], C::SpanInvalid, '/blocks/0/text/0'];
        yield 'unknown node' => [[['node' => 'core/image']], C::SpanUnknownNode, '/blocks/0/text/0/node'];
        yield 'unknown span key' => [[['t' => 'a', 'x' => 1]], C::SpanUnknownKey, '/blocks/0/text/0/x'];
        yield 'marks on node' => [[['node' => 'core/hard-break', 'marks' => []]], C::SpanMarksNotAllowed, '/blocks/0/text/0/marks'];
        yield 'marks not list' => [[['t' => 'a', 'marks' => ['type' => 'core/bold']]], C::SpanInvalid, '/blocks/0/text/0/marks'];
        yield 'mark not object' => [[['t' => 'a', 'marks' => ['bold']]], C::MarkNotObject, '/blocks/0/text/0/marks/0'];
        yield 'mark bad type' => [[['t' => 'a', 'marks' => [['type' => 'Bold']]]], C::MarkInvalidType, '/blocks/0/text/0/marks/0/type'];
        yield 'mark duplicate' => [[['t' => 'a', 'marks' => [['type' => 'core/bold'], ['type' => 'core/bold']]]], C::MarkDuplicate, '/blocks/0/text/0/marks/1/type'];
        yield 'mark unknown key' => [[['t' => 'a', 'marks' => [['type' => 'core/bold', 'x' => 1]]]], C::MarkUnknownKey, '/blocks/0/text/0/marks/0/x'];
        yield 'mark unknown attr' => [[['t' => 'a', 'marks' => [['type' => 'core/bold', 'attrs' => ['x' => 1]]]]], C::MarkUnknownAttribute, '/blocks/0/text/0/marks/0/attrs/x'];
        yield 'link missing href' => [[['t' => 'a', 'marks' => [['type' => 'core/link']]]], C::MarkMissingAttribute, '/blocks/0/text/0/marks/0/attrs'];
        yield 'mark attrs list' => [[['t' => 'a', 'marks' => [['type' => 'core/link', 'attrs' => [1]]]]], C::MarkAttrsNotObject, '/blocks/0/text/0/marks/0/attrs'];
        yield 'lang invalid' => [[['t' => 'a', 'marks' => [['type' => 'core/lang', 'attrs' => ['tag' => 'xx_YY']]]]], C::MarkInvalidLanguage, '/blocks/0/text/0/marks/0/attrs'];
        yield 'lang not canonical' => [[['t' => 'a', 'marks' => [['type' => 'core/lang', 'attrs' => ['tag' => 'en-us']]]]], C::MarkInvalidLanguage, '/blocks/0/text/0/marks/0/attrs'];
        yield 'invalid utf8' => [[['t' => "\xC3\x28"]], C::StringInvalidUtf8, '/blocks/0/text/0/t'];
    }

    /**
     * @param list<mixed> $text
     */
    #[Test]
    #[DataProvider('spanCases')]
    public function spanAndMarkRules(array $text, C $code, string $pointer): void
    {
        $this->assertViolation($this->validator()->validate(self::doc([self::paragraph(self::ID1, $text)])), $code, $pointer);
    }

    #[Test]
    public function validLangTagsAndHardBreakPass(): void
    {
        $text = [['t' => 'a', 'marks' => [['type' => 'core/lang', 'attrs' => ['tag' => 'pt-BR']]]], ['node' => 'core/hard-break']];
        self::assertTrue($this->validator()->validate(self::doc([self::paragraph(self::ID1, $text)]))->isValid());
    }

    #[Test]
    public function codeBlockRejectsMarks(): void
    {
        $block = ['id' => self::ID1, 'type' => 'core/code', 'v' => 1, 'attrs' => [], 'text' => [['t' => 'a', 'marks' => [['type' => 'core/bold']]]]];
        $this->assertViolation($this->validator()->validate(self::doc([$block])), C::SpanMarksNotAllowed, '/blocks/0/text/0/marks');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeUrls(): iterable
    {
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'javascript upper' => ['JavaScript:alert(1)'];
        yield 'data' => ['data:text/html;base64,AAAA'];
        yield 'vbscript' => ['vbscript:msgbox'];
        yield 'ftp' => ['ftp://example.com/'];
        yield 'file' => ['file:///etc/passwd'];
        yield 'tab in scheme' => ["java\tscript:alert(1)"];
        yield 'newline in scheme' => ["java\nscript:alert(1)"];
        yield 'leading space' => [' javascript:alert(1)'];
        yield 'nul' => ["https://example.com/\0"];
        yield 'protocol relative' => ['//example.com/'];
        yield 'backslash' => ['/\\example.com'];
        yield 'colon first segment' => ['a:b'];
        yield 'empty' => [''];
    }

    #[Test]
    #[DataProvider('unsafeUrls')]
    public function unsafeUrlsAreRejected(string $href): void
    {
        $result = $this->validator()->validate(self::doc([self::link(['href' => $href])]));
        self::assertFalse($result->isValid());
        self::assertNotSame([], self::summary($result));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function safeUrls(): iterable
    {
        yield 'https' => ['https://example.com/a?b=c#d'];
        yield 'http' => ['http://example.com'];
        yield 'mailto' => ['mailto:foo@example.com'];
        yield 'absolute path' => ['/docs/page'];
        yield 'relative' => ['../up'];
        yield 'relative file' => ['page.html'];
        yield 'fragment' => ['#top'];
        yield 'query' => ['?a=b'];
        yield 'colon after slash' => ['/a:b'];
    }

    #[Test]
    #[DataProvider('safeUrls')]
    public function safeUrlsAreAccepted(string $href): void
    {
        self::assertTrue($this->validator()->validate(self::doc([self::link(['href' => $href])]))->isValid());
    }

    #[Test]
    public function jsonPointerEscapesSpecialCharacters(): void
    {
        $block = self::paragraph(self::ID1);
        $block['a/b~c'] = 1;
        $this->assertViolation($this->validator()->validate(self::doc([$block])), C::BlockUnknownKey, '/blocks/0/a~1b~0c');
    }

    #[Test]
    public function limitBlocks(): void
    {
        $doc = self::doc([self::paragraph(self::ID1), self::paragraph(self::ID2)]);
        self::assertTrue($this->validator(blocks: 2)->validate($doc)->isValid());
        $this->assertViolation($this->validator(blocks: 1)->validate($doc), C::LimitBlocks, '/blocks/1');
    }

    #[Test]
    public function limitBlocksCountsNestedAndUnknownBlocks(): void
    {
        $doc = self::fixture('valid/unknown');
        $this->assertViolation($this->validator(blocks: 2)->validate($doc), C::LimitBlocks);
    }

    #[Test]
    public function limitSpans(): void
    {
        $doc = self::doc([self::paragraph(self::ID1, [['t' => 'a'], ['t' => 'b']])]);
        self::assertTrue($this->validator(spans: 2)->validate($doc)->isValid());
        $this->assertViolation($this->validator(spans: 1)->validate($doc), C::LimitSpans, '/blocks/0/text');
    }

    #[Test]
    public function limitSpansAppliesToUnknownBlocks(): void
    {
        $doc = self::doc([['id' => self::ID1, 'type' => 'acme/x', 'v' => 1, 'text' => [['t' => 'a'], ['t' => 'b']]]]);
        $this->assertViolation($this->validator(spans: 1)->validate($doc), C::LimitSpans, '/blocks/0/text');
    }

    #[Test]
    public function limitDepth(): void
    {
        $nest = static function (int $levels): array {
            $block = ['id' => sprintf('0193b6d2-7c1e-7a4b-9f1e-%012d', $levels), 'type' => 'acme/box', 'v' => 1, 'children' => []];
            for ($i = $levels - 1; $i >= 1; $i--) {
                $block = ['id' => sprintf('0193b6d2-7c1e-7a4b-9f1e-%012d', $i), 'type' => 'acme/box', 'v' => 1, 'children' => [$block]];
            }

            return $block;
        };
        self::assertTrue($this->validator(depth: 3)->validate(self::doc([$nest(3)]))->isValid());
        $this->assertViolation($this->validator(depth: 3)->validate(self::doc([$nest(4)])), C::LimitDepth, '/blocks/0/children/0/children/0/children/0');
        self::assertTrue($this->validator()->validate(self::doc([$nest(32)]))->isValid());
        $this->assertViolation($this->validator()->validate(self::doc([$nest(33)])), C::LimitDepth);
    }

    #[Test]
    public function limitSize(): void
    {
        $doc = self::doc([self::paragraph(self::ID1, [['t' => str_repeat('a', 300)]])]);
        $this->assertViolation($this->validator(size: 200)->validate($doc), C::LimitSize, '');
        self::assertTrue($this->validator(size: 1000)->validate($doc)->isValid());
    }

    #[Test]
    public function sizeIsMeasuredOnTheCanonicalForm(): void
    {
        $doc = self::doc([]);
        $size = strlen(\ChartaVacua\Content\Document\DocumentHasher::canonicalize($doc));
        self::assertTrue($this->validator(size: $size)->validate($doc)->isValid());
        $this->assertViolation($this->validator(size: $size - 1)->validate($doc), C::LimitSize);
    }

    /**
     * @return iterable<string, array{array<string, int>}>
     */
    public static function badLimits(): iterable
    {
        yield 'size above default' => [['size' => DocumentValidator::MAX_SIZE_BYTES + 1]];
        yield 'blocks above default' => [['blocks' => DocumentValidator::MAX_BLOCKS + 1]];
        yield 'depth above default' => [['depth' => DocumentValidator::MAX_DEPTH + 1]];
        yield 'spans above default' => [['spans' => DocumentValidator::MAX_SPANS + 1]];
        yield 'zero' => [['blocks' => 0]];
    }

    /**
     * @param array<string, int> $limits
     */
    #[Test]
    #[DataProvider('badLimits')]
    public function limitsCanOnlyBeLowered(array $limits): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->validator(...$limits);
    }

    #[Test]
    public function integerBeyondExactRangeIsRejected(): void
    {
        $block = ['id' => self::ID1, 'type' => 'acme/x', 'v' => 1, 'attrs' => ['n' => 9_007_199_254_740_992]];
        $this->assertViolation($this->validator()->validate(self::doc([$block])), C::NumberOutOfRange, '/blocks/0/attrs/n');
    }

    #[Test]
    public function floatInUnknownBlockIsRejected(): void
    {
        $block = ['id' => self::ID1, 'type' => 'acme/x', 'v' => 1, 'attrs' => ['n' => 1.5]];
        $this->assertViolation($this->validator()->validate(self::doc([$block])), C::NumberFloat, '/blocks/0/attrs/n');
    }

    #[Test]
    public function violationListIsBounded(): void
    {
        $blocks = [];
        for ($i = 0; $i < 300; $i++) {
            $blocks[] = 'x';
        }
        $result = $this->validator()->validate(self::doc($blocks));
        self::assertCount(DocumentValidator::MAX_VIOLATIONS + 1, $result->violations);
        self::assertSame(C::LimitViolations, $result->violations[DocumentValidator::MAX_VIOLATIONS]->code);
    }

    #[Test]
    public function validatorIsReusable(): void
    {
        $validator = $this->validator();
        self::assertFalse($validator->validate(['x'])->isValid());
        self::assertTrue($validator->validate(self::doc([]))->isValid());
    }

    #[Test]
    public function typeIdCollisionIsRejected(): void
    {
        $registry = TypeRegistry::core();
        $this->expectException(\InvalidArgumentException::class);
        $registry->registerBlock(new BlockType('core/paragraph', 1, new \stdClass(), true, null));
    }

    #[Test]
    public function malformedTypeIdIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new TypeRegistry())->registerBlock(new BlockType('paragraph', 1, new \stdClass(), true, null));
    }

    #[Test]
    public function extensionTypeCanBeRegistered(): void
    {
        $registry = TypeRegistry::core();
        $registry->registerBlock(new BlockType('acme/note', 1, (object) ['type' => 'object', 'additionalProperties' => false], true, null));
        $validator = new DocumentValidator($registry);
        $block = ['id' => self::ID1, 'type' => 'acme/note', 'v' => 1, 'attrs' => [], 'text' => []];
        $result = $validator->validate(self::doc([$block]));
        self::assertTrue($result->isValid());
        self::assertSame([], $result->unknownTypes);
    }
}
