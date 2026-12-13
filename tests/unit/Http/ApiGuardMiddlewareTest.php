<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Http;

use ChartaVacua\Http\ApiGuardMiddleware;
use ChartaVacua\Http\FieldError;
use ChartaVacua\Http\HttpErrorCode;
use ChartaVacua\Http\HttpProblem;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[CoversClass(ApiGuardMiddleware::class)]
#[CoversClass(FieldError::class)]
final class ApiGuardMiddlewareTest extends TestCase
{
    private static function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new Psr17Factory())->createResponse(204);
            }
        };
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function apiPaths(): iterable
    {
        yield 'root of the API' => ['/api'];
        yield 'versioned route' => ['/api/v1/contents'];
        yield 'unknown path below /api/' => ['/api/anything/else'];
        yield 'trailing slash' => ['/api/'];
    }

    #[Test]
    #[DataProvider('apiPaths')]
    public function everyApiPathIsForbiddenWhileTheFlagIsOff(string $path): void
    {
        try {
            (new ApiGuardMiddleware(false))->process(new ServerRequest('GET', $path), self::handler());
            self::fail('Expected a 403 problem.');
        } catch (HttpProblem $problem) {
            self::assertSame(403, $problem->status);
            self::assertSame(HttpErrorCode::ApiDisabled, $problem->errorCode());
        }
    }

    #[Test]
    #[DataProvider('apiPaths')]
    public function theFlagOpensTheApi(string $path): void
    {
        $response = (new ApiGuardMiddleware(true))->process(new ServerRequest('GET', $path), self::handler());

        self::assertSame(204, $response->getStatusCode());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherPaths(): iterable
    {
        yield 'readyz' => ['/readyz'];
        yield 'healthz' => ['/healthz'];
        yield 'root' => ['/'];
        yield 'similar prefix' => ['/apiary'];
        yield 'nested api' => ['/x/api/v1'];
    }

    #[Test]
    #[DataProvider('otherPaths')]
    public function otherPathsAreNotAffected(string $path): void
    {
        $response = (new ApiGuardMiddleware(false))->process(new ServerRequest('GET', $path), self::handler());

        self::assertSame(204, $response->getStatusCode());
    }

    #[Test]
    public function aFieldErrorAcceptsAPointerAndAStringCode(): void
    {
        $error = new FieldError('/fields/summary', 'field.max_length');

        self::assertSame('field.max_length', $error->codeValue());
        self::assertSame(HttpErrorCode::BadRequest->value, (new FieldError('title', HttpErrorCode::BadRequest))->codeValue());
    }

    #[Test]
    #[DataProvider('badFieldErrors')]
    public function aFieldErrorRejectsABadPointerOrCode(string $field, string $code): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new FieldError($field, $code);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badFieldErrors(): iterable
    {
        yield 'space in field' => ['/a b', 'input.type'];
        yield 'newline in field' => ["/a\n", 'input.type'];
        yield 'code without dot' => ['/a', 'type'];
        yield 'uppercase code' => ['/a', 'Input.Type'];
        yield 'free text code' => ['/a', 'the value was secret'];
    }
}
