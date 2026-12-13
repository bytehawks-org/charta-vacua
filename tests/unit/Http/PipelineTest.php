<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Http;

use ChartaVacua\Http\BodyLimitMiddleware;
use ChartaVacua\Http\CorrelationIdMiddleware;
use ChartaVacua\Http\DispatchHandler;
use ChartaVacua\Http\ErrorMiddleware;
use ChartaVacua\Http\HttpErrorCode;
use ChartaVacua\Http\HttpRouteException;
use ChartaVacua\Http\LocaleMiddleware;
use ChartaVacua\Http\Pipeline;
use ChartaVacua\Http\RequestContext;
use ChartaVacua\Http\RequestContextHolder;
use ChartaVacua\Http\Route;
use ChartaVacua\Http\RouterBuilder;
use ChartaVacua\Http\RoutingMiddleware;
use ChartaVacua\I18n\LocaleTag;
use ChartaVacua\I18n\MessageFormatTranslator;
use ChartaVacua\Kernel\Container\ContainerBuilder;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[CoversClass(Pipeline::class)]
#[CoversClass(\ChartaVacua\Http\PipelineStep::class)]
#[CoversClass(RoutingMiddleware::class)]
#[CoversClass(DispatchHandler::class)]
#[CoversClass(RequestContext::class)]
#[CoversClass(RequestContextHolder::class)]
final class PipelineTest extends TestCase
{
    /**
     * @param list<string> $log
     */
    private static function tracer(string $name, array &$log): MiddlewareInterface
    {
        return new class ($name, $log) implements MiddlewareInterface {
            /** @param list<string> $log */
            public function __construct(private readonly string $name, private array &$log) {}

            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                $this->log[] = 'in:' . $this->name;
                $response = $handler->handle($request->withAttribute('seen', [...(array) $request->getAttribute('seen', []), $this->name]));
                $this->log[] = 'out:' . $this->name;

                return $response->withAddedHeader('X-Trace', $this->name);
            }
        };
    }

    #[Test]
    public function runsMiddlewareInOrderAndUnwindsInReverse(): void
    {
        $log = [];
        $factory = new Psr17Factory();
        $final = new class ($factory, $log) implements RequestHandlerInterface {
            /** @param list<string> $log */
            public function __construct(private readonly Psr17Factory $factory, private array &$log) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->log[] = 'final:' . implode(',', array_filter((array) $request->getAttribute('seen'), is_string(...)));

                return $this->factory->createResponse(200);
            }
        };
        $pipeline = new Pipeline([self::tracer('a', $log), self::tracer('b', $log), self::tracer('c', $log)], $final);

        $response = $pipeline->handle(new ServerRequest('GET', '/'));

        self::assertSame(['in:a', 'in:b', 'in:c', 'final:a,b,c', 'out:c', 'out:b', 'out:a'], $log);
        self::assertSame(['c', 'b', 'a'], $response->getHeader('X-Trace'));
    }

    #[Test]
    public function aPipelineIsReusableAcrossRequests(): void
    {
        $log = [];
        $factory = new Psr17Factory();
        $pipeline = new Pipeline([self::tracer('a', $log)], new class ($factory) implements RequestHandlerInterface {
            public function __construct(private readonly Psr17Factory $factory) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->factory->createResponse(204);
            }
        });

        $pipeline->handle(new ServerRequest('GET', '/'));
        $pipeline->handle(new ServerRequest('GET', '/'));

        self::assertSame(['in:a', 'out:a', 'in:a', 'out:a'], $log);
    }

    /**
     * Full M0 stack: correlation, locale, error, body limit, routing, dispatch.
     */
    private static function app(RequestContextHolder $holder): Pipeline
    {
        $factory = new Psr17Factory();
        $builder = new RouterBuilder();
        $builder->add(new Route('GET', '/items/{id}', 'item.get', 'charta/core', 'svc.item'));
        $builder->add(new Route('GET', '/boom', 'boom', 'charta/core', 'svc.missing'));
        $builder->add(new Route('GET', '/notahandler', 'nah', 'charta/core', 'svc.plain'));

        $containerBuilder = new ContainerBuilder();
        $containerBuilder->singleton('charta/core', 'svc.item', static fn(): RequestHandlerInterface => new class ($factory, $holder) implements RequestHandlerInterface {
            public function __construct(private readonly Psr17Factory $factory, private readonly RequestContextHolder $holder) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $context = $request->getAttribute(RequestContext::class);
                self::assertSameContext($context, $this->holder->get());
                \assert($context instanceof RequestContext);

                return $this->factory->createResponse(200)->withBody($this->factory->createStream(json_encode([
                    'id' => $request->getAttribute('id'),
                    'locale' => $context->locale->value,
                    'principal' => $context->principal,
                ], JSON_THROW_ON_ERROR)));
            }

            private static function assertSameContext(mixed $a, RequestContext $b): void
            {
                if ($a !== $b) {
                    throw new \LogicException('Holder and attribute differ.');
                }
            }
        });
        $containerBuilder->singleton('charta/core', 'svc.plain', static fn(): object => new \stdClass());
        $container = $containerBuilder->build();

        $translator = new MessageFormatTranslator(
            new \ChartaVacua\I18n\CatalogRepository(new class implements \ChartaVacua\I18n\CatalogSource {
                public function catalogDirectories(): array
                {
                    return ['charta/core' => dirname(__DIR__, 3) . '/packages/kernel/locales'];
                }
            }),
            LocaleTag::fromString('en'),
        );
        $en = LocaleTag::fromString('en');

        return new Pipeline([
            new CorrelationIdMiddleware(),
            new LocaleMiddleware([$en, LocaleTag::fromString('it')], $en, $holder),
            new ErrorMiddleware($translator, $en, $factory, $factory),
            new BodyLimitMiddleware(16, $factory),
            new RoutingMiddleware($builder->build()),
        ], new DispatchHandler($container));
    }

    private static function code(ResponseInterface $response): mixed
    {
        $data = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        return is_array($data) ? ($data['code'] ?? null) : null;
    }

    #[Test]
    public function theFullStackRoutesAndExposesTheRequestContext(): void
    {
        $holder = new RequestContextHolder();
        $request = (new ServerRequest('GET', '/items/42'))->withHeader('Accept-Language', 'it-IT,it;q=0.9')->withHeader('X-Request-Id', 'abcdefgh-1234');

        $response = self::app($holder)->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"id":"42","locale":"it","principal":null}', (string) $response->getBody());
        self::assertSame('it', $response->getHeaderLine('Content-Language'));
        self::assertSame('abcdefgh-1234', $response->getHeaderLine('X-Request-Id'));
        self::assertSame('abcdefgh-1234', $holder->get()->correlationId);
    }

    #[Test]
    public function theFullStackMapsRoutingAndBodyProblems(): void
    {
        $app = self::app(new RequestContextHolder());

        $notFound = $app->handle(new ServerRequest('GET', '/nope'));
        self::assertSame(404, $notFound->getStatusCode());
        self::assertSame('http.not_found', self::code($notFound));
        self::assertSame('en', $notFound->getHeaderLine('Content-Language'));
        self::assertNotSame('', $notFound->getHeaderLine('X-Request-Id'));

        $wrongMethod = $app->handle(new ServerRequest('POST', '/items/1'));
        self::assertSame(405, $wrongMethod->getStatusCode());
        self::assertSame('GET, HEAD', $wrongMethod->getHeaderLine('Allow'));

        $tooLarge = $app->handle((new ServerRequest('POST', '/items/1', ['Content-Length' => '99'])));
        self::assertSame(413, $tooLarge->getStatusCode());
        // The limit runs before routing: it wins over the 405 above.
        self::assertSame('http.payload_too_large', self::code($tooLarge));
    }

    #[Test]
    public function aMissingOrInvalidHandlerServiceIsAnInternalError(): void
    {
        $app = self::app(new RequestContextHolder());

        foreach (['/boom', '/notahandler'] as $path) {
            $response = $app->handle(new ServerRequest('GET', $path));
            self::assertSame(500, $response->getStatusCode(), $path);
            self::assertSame('http.internal_error', self::code($response));
        }
    }

    #[Test]
    public function dispatchReportsAHandlerServiceProblemWithTheRouteCode(): void
    {
        $container = (new ContainerBuilder())->build();
        $request = (new ServerRequest('GET', '/x'))->withAttribute(Route::class, new Route('GET', '/x', 'x', 'o', 'svc.none'));

        try {
            (new DispatchHandler($container))->handle($request);
            self::fail('Expected an exception.');
        } catch (HttpRouteException $e) {
            self::assertSame(HttpErrorCode::RouteHandlerInvalid, $e->httpCode);
        }
    }

    #[Test]
    public function theHolderFailsWithoutAContext(): void
    {
        $holder = new RequestContextHolder();

        self::assertFalse($holder->has());
        $this->expectException(\LogicException::class);
        $holder->get();
    }
}
