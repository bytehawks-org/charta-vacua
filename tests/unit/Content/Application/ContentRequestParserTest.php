<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Content\Application;

use ChartaVacua\Content\Application\ContentRequestParser;
use ChartaVacua\Content\Application\ContentViolation;
use ChartaVacua\Content\Application\ValidationFailedException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ContentRequestParser::class)]
#[CoversClass(ValidationFailedException::class)]
final class ContentRequestParserTest extends TestCase
{
    private const string GROUP = '0193b6d2-7c1e-7a4b-9f1e-2d3c4b5a6f70';

    /**
     * @return array<string, mixed>
     */
    private static function body(): array
    {
        return ['type' => 'core/page', 'locale' => 'en', 'title' => 'T', 'document' => ['format' => 'charta.content', 'version' => 1, 'blocks' => []]];
    }

    /**
     * @param array<array-key, mixed> $body
     *
     * @return list<string> "pointer code" of every violation
     */
    private static function violations(array $body, bool $revision = false): array
    {
        try {
            $parser = new ContentRequestParser();
            $revision ? $parser->parseRevision($body) : $parser->parseCreate($body);
        } catch (ValidationFailedException $e) {
            return array_map(static fn(ContentViolation $v): string => $v->pointer . ' ' . $v->code, $e->violations);
        }

        return [];
    }

    #[Test]
    public function aMinimalCreateBodyGetsItsDefaults(): void
    {
        $request = (new ContentRequestParser())->parseCreate(self::body());

        self::assertSame('core/page', $request->type);
        self::assertNull($request->slug);
        self::assertSame([], $request->fields);
        self::assertNull($request->translationGroupId);
    }

    #[Test]
    public function aFullCreateBodyIsParsed(): void
    {
        $request = (new ContentRequestParser())->parseCreate([...self::body(), 'slug' => 'a-b', 'fields' => ['summary' => 's'], 'translationGroupId' => self::GROUP]);

        self::assertSame('a-b', $request->slug);
        self::assertSame(['summary' => 's'], $request->fields);
        self::assertSame(self::GROUP, $request->translationGroupId?->toString());
    }

    #[Test]
    public function everyMissingRequiredKeyIsReportedAtOnce(): void
    {
        self::assertSame(
            ['/type input.required', '/locale input.required', '/title input.required', '/document input.required'],
            self::violations([]),
        );
    }

    #[Test]
    public function aBodyThatIsNotAnObjectIsReportedAtTheRoot(): void
    {
        self::assertSame([' input.type'], self::violations(['a', 'b']));
        $parser = new ContentRequestParser();
        $this->expectException(ValidationFailedException::class);
        $parser->parseCreate('text');
    }

    #[Test]
    public function typesUnknownKeysAndTheGroupSyntaxAreChecked(): void
    {
        $found = self::violations([...self::body(), 'type' => 5, 'slug' => [], 'fields' => ['a'], 'document' => 'x', 'translationGroupId' => 'ABC', 'extra/key' => 1]);

        self::assertEqualsCanonicalizing(
            ['/extra~1key input.unknown_key', '/type input.type', '/slug input.type', '/fields input.type', '/document input.type', '/translationGroupId input.format'],
            $found,
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function titles(): iterable
    {
        yield 'empty' => ['', 'input.empty'];
        yield 'blank' => ["  \t ", 'input.empty'];
        yield 'too long' => [str_repeat('é', 501), 'input.too_long'];
        yield 'nul' => ["a\0b", 'input.format'];
        yield 'invalid utf-8' => ["\xC3\x28", 'input.format'];
    }

    #[Test]
    #[DataProvider('titles')]
    public function aBadTitleIsReported(string $title, string $code): void
    {
        self::assertSame(['/title ' . $code], self::violations([...self::body(), 'title' => $title]));
    }

    #[Test]
    public function theTitleIsNormalizedToNfcAndTheLimitCountsCharacters(): void
    {
        $request = (new ContentRequestParser())->parseCreate([...self::body(), 'title' => "Cafe\u{0301}"]);
        self::assertSame("Caf\u{00E9}", $request->title);

        $max = (new ContentRequestParser())->parseCreate([...self::body(), 'title' => str_repeat('é', 500)]);
        self::assertSame(500, mb_strlen($max->title));
    }

    #[Test]
    public function aRevisionBodyNeedsTitleAndDocumentAndRejectsCreateKeys(): void
    {
        self::assertSame(['/title input.required', '/document input.required'], self::violations([], revision: true));
        self::assertSame(['/slug input.unknown_key'], self::violations(['title' => 'T', 'document' => [], 'slug' => 'x'], revision: true));
        $revision = (new ContentRequestParser())->parseRevision(['title' => 'T', 'document' => ['format' => 'charta.content']]);
        self::assertSame([], $revision->fields);
    }

    #[Test]
    public function aViolationNeverCarriesTheSubmittedValue(): void
    {
        try {
            (new ContentRequestParser())->parseCreate([...self::body(), 'title' => 'secret-title', 'locale' => 7]);
            self::fail('A validation failure was expected.');
        } catch (ValidationFailedException $e) {
            self::assertStringNotContainsString('secret-title', serialize($e->violations) . $e->getMessage());
        }
    }
}
