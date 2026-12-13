<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Http;

use ChartaVacua\Http\CorrelationIdMiddleware;
use ChartaVacua\Http\ErrorMiddleware;
use ChartaVacua\Http\FieldError;
use ChartaVacua\Http\HttpErrorCode;
use ChartaVacua\Http\HttpProblem;
use ChartaVacua\Http\RequestContext;
use ChartaVacua\I18n\CatalogRepository;
use ChartaVacua\I18n\CatalogSource;
use ChartaVacua\I18n\LocaleTag;
use ChartaVacua\I18n\MessageFormatTranslator;
use ChartaVacua\I18n\Translator;
use ChartaVacua\Kernel\Error\ErrorCode;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[CoversClass(ErrorMiddleware::class)]
#[CoversClass(FieldError::class)]
final class ErrorMiddlewareTest extends TestCase
{
    private const string SECRET = 'S3CRET-db-password /var/www/secret.php SELECT * FROM users';

    private static function translator(): MessageFormatTranslator
    {
        return new MessageFormatTranslator(
            new CatalogRepository(new class implements CatalogSource {
                public function catalogDirectories(): array
                {
                    return ['charta/core' => dirname(__DIR__, 3) . '/packages/kernel/locales'];
                }
            }),
            LocaleTag::fromString('en'),
        );
    }

    private static function middleware(?Translator $translator = null, ?\Closure $onUnhandled = null): ErrorMiddleware
    {
        $factory = new Psr17Factory();

        return new ErrorMiddleware($translator ?? self::translator(), LocaleTag::fromString('en'), $factory, $factory, $onUnhandled);
    }

    private static function request(string $locale = 'en'): ServerRequestInterface
    {
        return (new ServerRequest('GET', '/'))
            ->withAttribute(RequestContext::class, new RequestContext('corr-12345678', LocaleTag::fromString($locale)));
    }

    private static function throwing(\Throwable $e): RequestHandlerInterface
    {
        return new class ($e) implements RequestHandlerInterface {
            public function __construct(private readonly \Throwable $e) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw $this->e;
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function body(ResponseInterface $response): array
    {
        $data = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return array_combine(array_map('strval', array_keys($data)), $data);
    }

    #[Test]
    public function passesASuccessfulResponseThrough(): void
    {
        $factory = new Psr17Factory();
        $ok = new class ($factory) implements RequestHandlerInterface {
            public function __construct(private readonly Psr17Factory $factory) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->factory->createResponse(201);
            }
        };

        self::assertSame(201, self::middleware()->process(self::request(), $ok)->getStatusCode());
    }

    #[Test]
    public function rendersAProblemAsRfc9457InTheNegotiatedLocale(): void
    {
        $problem = new HttpProblem(404, HttpErrorCode::NotFound, self::SECRET);

        $en = self::middleware()->process(self::request('en'), self::throwing($problem));
        $it = self::middleware()->process(self::request('it'), self::throwing($problem));

        self::assertSame(404, $en->getStatusCode());
        self::assertSame('application/problem+json', $en->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $en->getHeaderLine('Cache-Control'));
        self::assertSame([
            'type' => 'about:blank',
            'title' => 'The resource was not found.',
            'status' => 404,
            'code' => 'http.not_found',
            'correlationId' => 'corr-12345678',
        ], self::body($en));
        self::assertSame('La risorsa non è stata trovata.', self::body($it)['title']);
        self::assertSame('http.not_found', self::body($it)['code']);
    }

    #[Test]
    public function keepsHeadersAndFieldErrorsOfAProblem(): void
    {
        $problem = new HttpProblem(
            405,
            HttpErrorCode::MethodNotAllowed,
            errors: [new FieldError('title', HttpErrorCode::BadRequest), new FieldError('items[0].id', HttpErrorCode::BadRequest)],
            headers: ['Allow' => 'GET, HEAD'],
        );

        $response = self::middleware()->process(self::request(), self::throwing($problem));

        self::assertSame('GET, HEAD', $response->getHeaderLine('Allow'));
        self::assertSame([
            ['field' => 'title', 'code' => 'http.bad_request'],
            ['field' => 'items[0].id', 'code' => 'http.bad_request'],
        ], self::body($response)['errors']);
    }

    #[Test]
    public function aFieldErrorRejectsAnArbitraryFieldName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FieldError("bad field\n", HttpErrorCode::BadRequest);
    }

    #[Test]
    public function mapsAnyThrowableTo500WithoutLeakingItsDetails(): void
    {
        $reported = [];
        $middleware = self::middleware(onUnhandled: static function (\Throwable $e, string $id) use (&$reported): void {
            $reported[] = [$e->getMessage(), $id];
        });
        $throwables = [
            new \RuntimeException(self::SECRET),
            new \TypeError(self::SECRET),
            new \PDOException(self::SECRET),
            new \ErrorException(self::SECRET),
            new HttpProblem(500, HttpErrorCode::InternalError, self::SECRET, previous: new \RuntimeException(self::SECRET)),
        ];

        foreach ($throwables as $throwable) {
            $response = $middleware->process(self::request(), self::throwing($throwable));

            self::assertSame(500, $response->getStatusCode());
            $dump = (string) $response->getBody() . json_encode($response->getHeaders(), JSON_THROW_ON_ERROR);
            foreach (['S3CRET', 'password', '/var/www', 'SELECT', 'secret.php', '.php', 'Stack trace', 'RuntimeException'] as $needle) {
                self::assertStringNotContainsString($needle, $dump);
            }
            self::assertSame('http.internal_error', self::body($response)['code']);
            self::assertSame('An internal error occurred.', self::body($response)['title']);
        }
        // Plain throwables (not HttpProblem) reach the log callback with the correlation ID.
        self::assertCount(4, $reported);
        self::assertSame(self::SECRET, $reported[0][0]);
        self::assertSame('', $reported[0][1]);
    }

    #[Test]
    public function aFailingLogCallbackDoesNotBreakTheResponse(): void
    {
        $middleware = self::middleware(onUnhandled: static function (): never {
            throw new \RuntimeException('log down');
        });

        $response = $middleware->process(self::request(), self::throwing(new \RuntimeException('x')));

        self::assertSame(500, $response->getStatusCode());
    }

    #[Test]
    public function fallsBackToTheCodeWhenTheTranslatorFails(): void
    {
        $broken = new class implements Translator {
            public function translate(string $owner, string $key, array $args = [], ?LocaleTag $locale = null): string
            {
                throw new \RuntimeException('translator down');
            }

            public function translateError(ErrorCode $code, array $args = [], ?LocaleTag $locale = null): string
            {
                throw new \RuntimeException('translator down');
            }
        };

        $response = self::middleware($broken)->process(self::request(), self::throwing(new HttpProblem(404, HttpErrorCode::NotFound)));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('http.not_found', self::body($response)['title']);
    }

    #[Test]
    public function usesTheDefaultLocaleAndTheCorrelationAttributeWithoutAContext(): void
    {
        $request = (new ServerRequest('GET', '/'))->withAttribute(CorrelationIdMiddleware::ATTRIBUTE, 'attr-id-1234');

        $response = self::middleware()->process($request, self::throwing(new HttpProblem(404, HttpErrorCode::NotFound)));

        self::assertSame('The resource was not found.', self::body($response)['title']);
        self::assertSame('attr-id-1234', self::body($response)['correlationId']);
    }

    #[Test]
    public function aJsonEncodingFailureGivesAFixedBody(): void
    {
        // A header value PSR-7 refuses makes rendering fail; the fixed body must still be valid JSON.
        $problem = new HttpProblem(400, HttpErrorCode::BadRequest, headers: ["Bad\nName" => 'x']);

        $response = self::middleware()->process(self::request(), self::throwing($problem));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('http.internal_error', self::body($response)['code']);
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
    }
}
