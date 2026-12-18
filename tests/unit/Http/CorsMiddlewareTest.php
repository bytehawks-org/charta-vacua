<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Http;

use ChartaVacua\Http\CorsMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class CorsMiddlewareTest extends TestCase
{
    private const string ALLOWED = 'https://cms.example.com';

    private static function middleware(): CorsMiddleware
    {
        return new CorsMiddleware([self::ALLOWED], new Psr17Factory());
    }

    private static function handler(int &$calls): RequestHandlerInterface
    {
        return new class ($calls) implements RequestHandlerInterface {
            public function __construct(private int &$calls) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                ++$this->calls;

                return (new Psr17Factory())->createResponse(200);
            }
        };
    }

    #[Test]
    public function aRequestWithoutOriginIsPassedThroughUntouched(): void
    {
        $calls = 0;
        $response = self::middleware()->process(new ServerRequest('GET', '/api/v1/x'), self::handler($calls));

        self::assertSame(1, $calls);
        self::assertFalse($response->hasHeader('Vary'));
        self::assertFalse($response->hasHeader('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function anAllowedOriginIsEchoedExactlyWithCredentialsAndVary(): void
    {
        $calls = 0;
        $response = self::middleware()->process(new ServerRequest('GET', '/api/v1/x', ['Origin' => self::ALLOWED]), self::handler($calls));

        self::assertSame(self::ALLOWED, $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('true', $response->getHeaderLine('Access-Control-Allow-Credentials'));
        self::assertSame('Origin', $response->getHeaderLine('Vary'));
        self::assertNotSame('*', $response->getHeaderLine('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function anUnknownOriginGetsNoCorsHeadersButStillVaries(): void
    {
        $calls = 0;
        $response = self::middleware()->process(new ServerRequest('GET', '/api/v1/x', ['Origin' => 'https://evil.example.org']), self::handler($calls));

        self::assertSame(1, $calls);
        self::assertFalse($response->hasHeader('Access-Control-Allow-Origin'));
        self::assertFalse($response->hasHeader('Access-Control-Allow-Credentials'));
        self::assertSame('Origin', $response->getHeaderLine('Vary'));
    }

    #[Test]
    public function anAllowedPreflightIsAnsweredWithoutCallingTheHandler(): void
    {
        $calls = 0;
        $request = new ServerRequest('OPTIONS', '/api/v1/x', ['Origin' => self::ALLOWED, 'Access-Control-Request-Method' => 'PUT']);
        $response = self::middleware()->process($request, self::handler($calls));

        self::assertSame(0, $calls);
        self::assertSame(204, $response->getStatusCode());
        self::assertSame(self::ALLOWED, $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame(CorsMiddleware::ALLOWED_METHODS, $response->getHeaderLine('Access-Control-Allow-Methods'));
        self::assertSame('Content-Type, X-CSRF-Token, If-Match, Authorization', $response->getHeaderLine('Access-Control-Allow-Headers'));
        self::assertSame('600', $response->getHeaderLine('Access-Control-Max-Age'));
        self::assertSame('Origin', $response->getHeaderLine('Vary'));
    }

    #[Test]
    public function aPreflightFromAnUnknownOriginIsNotAnswered(): void
    {
        $calls = 0;
        $request = new ServerRequest('OPTIONS', '/api/v1/x', ['Origin' => 'https://evil.example.org', 'Access-Control-Request-Method' => 'PUT']);
        $response = self::middleware()->process($request, self::handler($calls));

        self::assertSame(1, $calls);
        self::assertFalse($response->hasHeader('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function twoOriginHeadersAreNeverAllowed(): void
    {
        $calls = 0;
        $request = (new ServerRequest('GET', '/api/v1/x'))->withHeader('Origin', [self::ALLOWED, self::ALLOWED]);

        self::assertFalse(self::middleware()->process($request, self::handler($calls))->hasHeader('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function theConstructorRejectsAWildcardAndOtherInvalidOrigins(): void
    {
        foreach (['*', 'https://cms.example.com/path', 'null', 'cms.example.com'] as $bad) {
            try {
                new CorsMiddleware([$bad], new Psr17Factory());
                self::fail('Accepted ' . $bad);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
