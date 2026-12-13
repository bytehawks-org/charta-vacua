<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Content\Domain;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Content\Domain\Pagination\PageRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(PageRequest::class)]
final class PageRequestTest extends TestCase
{
    #[Test]
    public function theDefaultLimitIs20AndThereIsNoCursor(): void
    {
        $page = PageRequest::of(null, null);

        self::assertSame(20, $page->limit);
        self::assertNull($page->key);
    }

    #[Test]
    public function theLimitBoundsAreAcceptedAndOneBeyondThemIsRejected(): void
    {
        self::assertSame(1, PageRequest::of(1, null)->limit);
        self::assertSame(100, PageRequest::of(100, null)->limit);
        foreach ([0, 101, -5] as $limit) {
            try {
                PageRequest::of($limit, null);
                self::fail('The limit ' . $limit . ' must be rejected.');
            } catch (ContentException $e) {
                self::assertSame(ContentErrorCode::PaginationInvalidLimit, $e->contentCode);
            }
        }
    }

    #[Test]
    public function aCursorRoundTripsThroughBase64UrlWithoutPadding(): void
    {
        $key = "0193b6d2-7c1e-7a4b-9f1e-2d3c4b5a6f70\xFF";
        $cursor = PageRequest::encode($key);

        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]+\z/', $cursor);
        self::assertSame($key, PageRequest::of(5, $cursor)->key);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badCursors(): iterable
    {
        yield 'empty' => [''];
        yield 'not base64url' => ['a+b/c='];
        yield 'with padding' => ['YQ=='];
        yield 'non canonical encoding' => ['YR'];
        yield 'too long' => [str_repeat('A', 201)];
        yield 'space' => ['ab cd'];
    }

    #[Test]
    #[DataProvider('badCursors')]
    public function aMalformedCursorIsRejected(string $cursor): void
    {
        $this->expectException(ContentException::class);

        PageRequest::of(null, $cursor);
    }
}
