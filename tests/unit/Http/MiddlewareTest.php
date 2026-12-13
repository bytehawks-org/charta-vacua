<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Http;

use ChartaVacua\Http\BodyLimitMiddleware;
use ChartaVacua\Http\CorrelationIdMiddleware;
use ChartaVacua\Http\HttpErrorCode;
use ChartaVacua\Http\HttpProblem;
use ChartaVacua\Http\LocaleMiddleware;
use ChartaVacua\Http\RequestContext;
use ChartaVacua\Http\RequestContextHolder;
use ChartaVacua\I18n\LocaleTag;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[CoversClass(CorrelationIdMiddleware::class)]
#[CoversClass(BodyLimitMiddleware::class)]
#[CoversClass(LocaleMiddleware::class)]
#[CoversClass(HttpProblem::class)]
final class MiddlewareTest extends TestCase
{
    /** Captures the request that reaches the handler. */
    private static function capture(?ServerRequestInterface &$seen): RequestHandlerInterface
    {
        return new class ($seen) implements RequestHandlerInterface {
            public function __construct(private ?ServerRequestInterface &$seen) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->seen = $request;

                return (new Psr17Factory())->createResponse(200);
            }
        };
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validIds(): iterable
    {
        yield 'min length' => ['abcd1234'];
        yield 'uuid' => ['123e4567-e89b-12d3-a456-426614174000'];
        yield 'max length' => [str_repeat('a', 64)];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidIds(): iterable
    {
        yield 'too short' => ['abc1234'];
        yield 'too long' => [str_repeat('a', 65)];
        yield 'underscore' => ['abcd_1234'];
        yield 'space' => ['abcd 1234'];
        yield 'comma list' => ['abcd1234, efgh5678'];
        yield 'injection' => ['abcd1234<script>'];
        yield 'empty' => [''];
    }

    #[Test]
    #[DataProvider('validIds')]
    public function acceptsAWellFormedCorrelationId(string $id): void
    {
        $seen = null;
        $response = (new CorrelationIdMiddleware())->process((new ServerRequest('GET', '/'))->withHeader('X-Request-Id', $id), self::capture($seen));

        self::assertSame($id, $response->getHeaderLine('X-Request-Id'));
        self::assertSame($id, $seen?->getAttribute(CorrelationIdMiddleware::ATTRIBUTE));
    }

    #[Test]
    #[DataProvider('invalidIds')]
    public function replacesAMalformedCorrelationId(string $id): void
    {
        $seen = null;
        $request = new ServerRequest('GET', '/', ['X-Request-Id' => $id]);
        $response = (new CorrelationIdMiddleware())->process($request, self::capture($seen));

        $out = $response->getHeaderLine('X-Request-Id');
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/D', $out);
        self::assertSame($out, $seen?->getAttribute(CorrelationIdMiddleware::ATTRIBUTE));
    }

    #[Test]
    public function generatesADistinctIdPerRequest(): void
    {
        $seen = null;
        $m = new CorrelationIdMiddleware();
        $a = $m->process(new ServerRequest('GET', '/'), self::capture($seen))->getHeaderLine('X-Request-Id');
        $b = $m->process(new ServerRequest('GET', '/'), self::capture($seen))->getHeaderLine('X-Request-Id');

        self::assertNotSame($a, $b);
    }

    #[Test]
    public function rejectsADeclaredBodyAboveTheLimitWithoutReadingIt(): void
    {
        $factory = new Psr17Factory();
        $body = new class implements \Psr\Http\Message\StreamInterface {
            public bool $touched = false;

            public function __toString(): string
            {
                $this->touched = true;

                return '';
            }

            public function close(): void {}

            public function detach()
            {
                return null;
            }

            public function getSize(): ?int
            {
                return null;
            }

            public function tell(): int
            {
                return 0;
            }

            public function eof(): bool
            {
                $this->touched = true;

                return true;
            }

            public function isSeekable(): bool
            {
                return false;
            }

            public function seek(int $offset, int $whence = SEEK_SET): void {}

            public function rewind(): void {}

            public function isWritable(): bool
            {
                return false;
            }

            public function write(string $string): int
            {
                return 0;
            }

            public function isReadable(): bool
            {
                return true;
            }

            public function read(int $length): string
            {
                $this->touched = true;

                return '';
            }

            public function getContents(): string
            {
                $this->touched = true;

                return '';
            }

            public function getMetadata(?string $key = null)
            {
                return null;
            }
        };
        $request = (new ServerRequest('POST', '/', ['Content-Length' => '11']))->withBody($body);
        $seen = null;

        try {
            (new BodyLimitMiddleware(10, $factory))->process($request, self::capture($seen));
            self::fail('Expected a problem.');
        } catch (HttpProblem $p) {
            self::assertSame(413, $p->status);
            self::assertSame(HttpErrorCode::PayloadTooLarge, $p->errorCode());
        }
        self::assertFalse($body->touched);
        self::assertNull($seen);
    }

    #[Test]
    public function acceptsADeclaredBodyAtTheLimit(): void
    {
        $factory = new Psr17Factory();
        $seen = null;
        $request = (new ServerRequest('POST', '/', ['Content-Length' => '10'], str_repeat('a', 10)));

        (new BodyLimitMiddleware(10, $factory))->process($request, self::capture($seen));

        self::assertSame(str_repeat('a', 10), (string) $seen?->getBody());
    }

    #[Test]
    public function rejectsAnInvalidContentLength(): void
    {
        foreach (['abc', '-1', '10, 10', '1e3', ''] as $value) {
            $seen = null;
            try {
                (new BodyLimitMiddleware(10, new Psr17Factory()))->process(new ServerRequest('POST', '/', ['Content-Length' => $value]), self::capture($seen));
                self::fail('Expected a problem for "' . $value . '".');
            } catch (HttpProblem $p) {
                self::assertSame(400, $p->status);
            }
        }
    }

    #[Test]
    public function readsAtMostLimitPlusOneByteWhenTheLengthIsUnknown(): void
    {
        $factory = new Psr17Factory();
        $resource = fopen('php://memory', 'w+');
        self::assertIsResource($resource);
        fwrite($resource, str_repeat('x', 100000));
        rewind($resource);
        $stream = $factory->createStreamFromResource($resource);
        $request = (new ServerRequest('POST', '/'))->withBody($stream)->withHeader('Transfer-Encoding', 'chunked');
        $seen = null;

        try {
            (new BodyLimitMiddleware(10, $factory))->process($request, self::capture($seen));
            self::fail('Expected a problem.');
        } catch (HttpProblem $p) {
            self::assertSame(413, $p->status);
        }
        // Only limit + 1 bytes were consumed from the stream.
        self::assertSame(11, $stream->tell());
        self::assertNull($seen);
    }

    #[Test]
    public function passesAnUnknownLengthBodyThatFitsAndKeepsItReadable(): void
    {
        $factory = new Psr17Factory();
        $request = (new ServerRequest('POST', '/'))->withBody($factory->createStream('hello'))->withHeader('Transfer-Encoding', 'chunked');
        $seen = null;

        (new BodyLimitMiddleware(10, $factory))->process($request, self::capture($seen));
        self::assertSame('hello', (string) $seen?->getBody());

        $empty = null;
        (new BodyLimitMiddleware(0, $factory))->process(new ServerRequest('GET', '/'), self::capture($empty));
        self::assertSame('', (string) $empty?->getBody());
    }

    #[Test]
    public function negotiatesTheLocaleAndSetsTheContextAndHeaders(): void
    {
        $en = LocaleTag::fromString('en');
        $holder = new RequestContextHolder();
        $middleware = new LocaleMiddleware([$en, LocaleTag::fromString('it')], $en, $holder);
        $seen = null;
        $request = (new ServerRequest('GET', '/', ['Accept-Language' => 'it;q=0.8, en;q=0.5']))->withAttribute(CorrelationIdMiddleware::ATTRIBUTE, 'corr-1234');

        $response = $middleware->process($request, self::capture($seen));

        self::assertSame('it', $response->getHeaderLine('Content-Language'));
        self::assertSame('Accept-Language', $response->getHeaderLine('Vary'));
        $context = $seen?->getAttribute(RequestContext::class);
        self::assertInstanceOf(RequestContext::class, $context);
        self::assertSame('it', $context->locale->value);
        self::assertSame('corr-1234', $context->correlationId);
        self::assertNull($context->principal);
        self::assertSame($context, $holder->get());
    }

    #[Test]
    public function fallsBackToTheDefaultLocale(): void
    {
        $en = LocaleTag::fromString('en');
        $seen = null;
        $request = (new ServerRequest('GET', '/', ['Accept-Language' => 'de, fr;q=0.9']))->withAttribute(CorrelationIdMiddleware::ATTRIBUTE, 'corr-1234');

        $response = (new LocaleMiddleware([$en], $en))->process($request, self::capture($seen));

        self::assertSame('en', $response->getHeaderLine('Content-Language'));
    }

    #[Test]
    public function localeMiddlewareNeedsTheCorrelationMiddlewareBefore(): void
    {
        $en = LocaleTag::fromString('en');
        $seen = null;

        $this->expectException(\LogicException::class);
        (new LocaleMiddleware([$en], $en))->process(new ServerRequest('GET', '/'), self::capture($seen));
    }

    #[Test]
    public function aProblemRejectsAStatusOutsideTheErrorRange(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new HttpProblem(200, HttpErrorCode::NotFound);
    }
}
