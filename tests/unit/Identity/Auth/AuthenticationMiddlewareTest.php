<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity\Auth;

use ChartaVacua\Http\HttpProblem;
use ChartaVacua\Http\OriginPolicy;
use ChartaVacua\Http\RequestContext;
use ChartaVacua\Http\RequestContextHolder;
use ChartaVacua\I18n\LocaleTag;
use ChartaVacua\Identity\Auth\AuthenticationMiddleware;
use ChartaVacua\Identity\Auth\AuthenticationResult;
use ChartaVacua\Identity\Auth\Authenticator;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Auth\PrincipalAccessor;
use ChartaVacua\Identity\Auth\PrincipalKind;
use ChartaVacua\Identity\Domain\User\UserId;
use ChartaVacua\Identity\IdentityErrorCode;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[CoversClass(AuthenticationMiddleware::class)]
final class AuthenticationMiddlewareTest extends TestCase
{
    private const string ORIGIN = 'https://cms.example.com';
    private const string CSRF = 'csrf-token-value-0123456789';

    private static function principal(bool $mfa = true, ?string $csrf = self::CSRF): Principal
    {
        return new Principal(PrincipalKind::User, UserId::generate(), 'editor', 'Editor', 'sid', new \DateTimeImmutable('2026-01-01T00:00:00Z'), $mfa, $csrf);
    }

    private static function authenticator(AuthenticationResult $result): Authenticator
    {
        return new readonly class ($result) implements Authenticator {
            public function __construct(private AuthenticationResult $result) {}

            public function authenticate(ServerRequestInterface $request): AuthenticationResult
            {
                return $this->result;
            }
        };
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    private static function request(string $method, string $path, array $headers = []): ServerRequest
    {
        return (new ServerRequest($method, 'https://cms.example.com' . $path, $headers))
            ->withAttribute(RequestContext::class, new RequestContext('corr1234', LocaleTag::fromString('en')));
    }

    /**
     * Runs the middleware; returns the request seen by the handler (null when it was not reached) or the thrown problem.
     *
     * @return ServerRequestInterface|HttpProblem
     */
    /**
     * @param list<string> $extraAnonymous
     */
    private static function dispatch(AuthenticationResult $result, ServerRequest $request, ?RequestContextHolder $holder = null, array $extraAnonymous = []): ServerRequestInterface|HttpProblem
    {
        $seen = null;
        $handler = new class ($seen) implements RequestHandlerInterface {
            public function __construct(private ?ServerRequestInterface &$seen) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->seen = $request;

                return (new Psr17Factory())->createResponse(200);
            }
        };
        $middleware = new AuthenticationMiddleware(self::authenticator($result), new OriginPolicy([self::ORIGIN]), $holder, null, $extraAnonymous);
        try {
            $middleware->process($request, $handler);
        } catch (HttpProblem $e) {
            return $e;
        }

        return $seen ?? throw new \LogicException('The handler was not reached.');
    }

    private static function code(ServerRequestInterface|HttpProblem $outcome): string
    {
        self::assertInstanceOf(HttpProblem::class, $outcome);

        return (string) $outcome->errorCode()->value;
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unauthenticatedPaths(): iterable
    {
        yield 'protected' => ['/api/v1/contents'];
        yield 'unknown' => ['/api/v1/nothing-here'];
        yield 'api root' => ['/api'];
        yield 'api slash' => ['/api/'];
        yield 'public path wrong method' => ['/api/v1/auth/logout'];
    }

    #[Test]
    #[DataProvider('unauthenticatedPaths')]
    public function anAnonymousCallerGets401OnEveryApiPath(string $path): void
    {
        $outcome = self::dispatch(AuthenticationResult::anonymous(), self::request('GET', $path));

        self::assertInstanceOf(HttpProblem::class, $outcome);
        self::assertSame(401, $outcome->status);
        self::assertSame('identity.auth.required', self::code($outcome));
    }

    #[Test]
    public function anExpiredSessionFailureCodeIsReported(): void
    {
        $outcome = self::dispatch(AuthenticationResult::failed(IdentityErrorCode::SessionExpired), self::request('GET', '/api/v1/contents'));

        self::assertSame(401, $outcome instanceof HttpProblem ? $outcome->status : 0);
        self::assertSame('identity.session.expired', self::code($outcome));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function outsideTheApi(): iterable
    {
        yield 'healthz' => ['/healthz'];
        yield 'readyz' => ['/readyz'];
        yield 'encoded api spelling' => ['/%61pi/v1/contents'];
        yield 'lookalike prefix' => ['/apiary'];
        yield 'root' => ['/'];
    }

    #[Test]
    #[DataProvider('outsideTheApi')]
    public function pathsOutsideTheApiAreUntouched(string $path): void
    {
        self::assertInstanceOf(ServerRequestInterface::class, self::dispatch(AuthenticationResult::anonymous(), self::request('GET', $path)));
    }

    #[Test]
    public function theAnonymousOperationsPassWithoutAPrincipal(): void
    {
        foreach ([['POST', '/api/v1/auth/login'], ['GET', '/api/v1/auth/session'], ['POST', '/api/v1/auth/password-reset']] as [$method, $path]) {
            self::assertNotInstanceOf(HttpProblem::class, self::dispatch(AuthenticationResult::anonymous(), self::request($method, $path)), $method . ' ' . $path);
        }
    }

    #[Test]
    public function anExtraAnonymousOperationPassesWithoutCredentialsAndOnlyByLiteralMatch(): void
    {
        $extra = ['GET /api/docs', 'GET /api/openapi.json'];

        self::assertNotInstanceOf(HttpProblem::class, self::dispatch(AuthenticationResult::anonymous(), self::request('GET', '/api/docs'), null, $extra));
        self::assertNotInstanceOf(HttpProblem::class, self::dispatch(AuthenticationResult::anonymous(), self::request('GET', '/api/openapi.json'), null, $extra));
        foreach ([['POST', '/api/docs'], ['GET', '/api/docs/'], ['GET', '/api/docs/x'], ['GET', '/api/docsx'], ['GET', '/api/v1/audit'], ['GET', '/api/DOCS']] as [$method, $path]) {
            self::assertSame('identity.auth.required', self::code(self::dispatch(AuthenticationResult::anonymous(), self::request($method, $path), null, $extra)), $method . ' ' . $path);
        }
        // Without the extra list the same operation stays protected.
        self::assertSame('identity.auth.required', self::code(self::dispatch(AuthenticationResult::anonymous(), self::request('GET', '/api/docs'))));
    }

    #[Test]
    public function aPublicOperationWithAPresentWrongOriginIsRefused(): void
    {
        $outcome = self::dispatch(AuthenticationResult::anonymous(), self::request('POST', '/api/v1/auth/login', ['Origin' => 'https://evil.example.org']));

        self::assertSame(403, $outcome instanceof HttpProblem ? $outcome->status : 0);
        self::assertSame('identity.csrf.failed', self::code($outcome));
    }

    #[Test]
    public function aPublicOperationWithAMissingOrAllowedOriginPasses(): void
    {
        self::assertNotInstanceOf(HttpProblem::class, self::dispatch(AuthenticationResult::anonymous(), self::request('POST', '/api/v1/auth/login')));
        self::assertNotInstanceOf(HttpProblem::class, self::dispatch(AuthenticationResult::anonymous(), self::request('POST', '/api/v1/auth/login', ['Origin' => self::ORIGIN])));
    }

    #[Test]
    public function aCookieTogetherWithABearerIsAmbiguous(): void
    {
        $outcome = self::dispatch(AuthenticationResult::anonymous(), self::request('GET', '/api/v1/contents', ['Cookie' => '__Host-charta_session=abc', 'Authorization' => 'Bearer xyz']));

        self::assertSame(400, $outcome instanceof HttpProblem ? $outcome->status : 0);
        self::assertSame('identity.auth.ambiguous_credentials', self::code($outcome));
    }

    #[Test]
    public function aCookieWithANonBearerAuthorizationIsNotAmbiguous(): void
    {
        $outcome = self::dispatch(AuthenticationResult::authenticated(self::principal()), self::request('GET', '/api/v1/contents', ['Cookie' => '__Host-charta_session=abc', 'Authorization' => 'Basic Zm9v']));

        self::assertNotInstanceOf(HttpProblem::class, $outcome);
    }

    #[Test]
    public function thePrincipalReachesTheRequestAndTheHolder(): void
    {
        $principal = self::principal();
        $holder = new RequestContextHolder();
        $outcome = self::dispatch(AuthenticationResult::authenticated($principal), self::request('GET', '/api/v1/contents'), $holder);

        self::assertInstanceOf(ServerRequestInterface::class, $outcome);
        self::assertSame($principal, PrincipalAccessor::fromRequest($outcome));
        self::assertSame($principal, $holder->get()->principal);
        self::assertSame('corr1234', $holder->get()->correlationId);
    }

    #[Test]
    public function aSafeMethodNeedsNoCsrfToken(): void
    {
        self::assertNotInstanceOf(HttpProblem::class, self::dispatch(AuthenticationResult::authenticated(self::principal()), self::request('GET', '/api/v1/contents')));
    }

    #[Test]
    public function aMatchingTokenAndAllowedOriginPassOnEveryUnsafeMethod(): void
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $request = self::request($method, '/api/v1/contents', ['X-CSRF-Token' => self::CSRF, 'Origin' => self::ORIGIN]);

            self::assertNotInstanceOf(HttpProblem::class, self::dispatch(AuthenticationResult::authenticated(self::principal()), $request), $method);
        }
    }

    /**
     * @return iterable<string, array{array<string, string|list<string>>}>
     */
    public static function csrfFailures(): iterable
    {
        yield 'token missing' => [['Origin' => self::ORIGIN]];
        yield 'token wrong' => [['Origin' => self::ORIGIN, 'X-CSRF-Token' => 'wrong']];
        yield 'token prefix only' => [['Origin' => self::ORIGIN, 'X-CSRF-Token' => substr(self::CSRF, 0, 10)]];
        yield 'token duplicated' => [['Origin' => self::ORIGIN, 'X-CSRF-Token' => [self::CSRF, self::CSRF]]];
        yield 'origin missing' => [['X-CSRF-Token' => self::CSRF]];
        yield 'origin wrong' => [['Origin' => 'https://evil.example.org', 'X-CSRF-Token' => self::CSRF]];
        yield 'origin duplicated' => [['Origin' => [self::ORIGIN, self::ORIGIN], 'X-CSRF-Token' => self::CSRF]];
        yield 'both missing' => [[]];
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    #[Test]
    #[DataProvider('csrfFailures')]
    public function anAuthenticatedUnsafeCallWithABadTokenOrOriginIs403(array $headers): void
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $outcome = self::dispatch(AuthenticationResult::authenticated(self::principal()), self::request($method, '/api/v1/contents', $headers));

            self::assertSame(403, $outcome instanceof HttpProblem ? $outcome->status : 0, $method);
            self::assertSame('identity.csrf.failed', self::code($outcome));
        }
    }

    #[Test]
    public function theCsrfErrorNeverEchoesTheTokens(): void
    {
        $outcome = self::dispatch(AuthenticationResult::authenticated(self::principal()), self::request('POST', '/api/v1/contents', ['X-CSRF-Token' => 'attacker-supplied-value', 'Origin' => self::ORIGIN]));

        self::assertInstanceOf(HttpProblem::class, $outcome);
        $text = $outcome->getMessage() . json_encode($outcome->context());
        self::assertStringNotContainsString(self::CSRF, $text);
        self::assertStringNotContainsString('attacker-supplied-value', $text);
    }

    #[Test]
    public function anMfaPendingSessionReachesOnlyTheAllowedOperations(): void
    {
        $pending = AuthenticationResult::authenticated(self::principal(mfa: false));
        $headers = ['X-CSRF-Token' => self::CSRF, 'Origin' => self::ORIGIN];

        foreach ([['GET', '/api/v1/auth/session'], ['POST', '/api/v1/auth/logout'], ['POST', '/api/v1/auth/mfa']] as [$method, $path]) {
            self::assertNotInstanceOf(HttpProblem::class, self::dispatch($pending, self::request($method, $path, $headers)), $method . ' ' . $path);
        }
        foreach ([['GET', '/api/v1/contents'], ['POST', '/api/v1/contents'], ['POST', '/api/v1/auth/logout-all'], ['POST', '/api/v1/auth/password']] as [$method, $path]) {
            $outcome = self::dispatch($pending, self::request($method, $path, $headers));

            self::assertSame(403, $outcome instanceof HttpProblem ? $outcome->status : 0, $method . ' ' . $path);
            self::assertSame('identity.auth.mfa_required', self::code($outcome));
        }
    }

    #[Test]
    public function aSessionCallingAPublicUnsafeOperationAppliesTheOriginRuleOnly(): void
    {
        $session = AuthenticationResult::authenticated(self::principal());

        self::assertNotInstanceOf(HttpProblem::class, self::dispatch($session, self::request('POST', '/api/v1/auth/login')));
        $outcome = self::dispatch($session, self::request('POST', '/api/v1/auth/login', ['Origin' => 'https://evil.example.org']));
        self::assertSame('identity.csrf.failed', self::code($outcome));
    }

    #[Test]
    #[DataProvider('unsafeMethods')]
    public function aTokenPrincipalNeedsNoCsrfTokenAndNoOrigin(string $method): void
    {
        $token = new Principal(PrincipalKind::Token, UserId::generate(), 'editor', 'Editor', 'tid', new \DateTimeImmutable('2026-01-01T00:00:00Z'), true, null, ['content.item.read']);
        $outcome = self::dispatch(AuthenticationResult::authenticated($token), self::request($method, '/api/v1/contents'));

        self::assertInstanceOf(ServerRequestInterface::class, $outcome);
        self::assertSame($token, PrincipalAccessor::fromRequest($outcome));
    }

    #[Test]
    public function aTokenFailureGives401WithTheTokenCode(): void
    {
        $outcome = self::dispatch(AuthenticationResult::failed(IdentityErrorCode::TokenInvalid), self::request('GET', '/api/v1/contents'));

        self::assertSame(401, $outcome instanceof HttpProblem ? $outcome->status : 0);
        self::assertSame('identity.token.invalid', self::code($outcome));
    }

    #[Test]
    public function aSessionCookieTogetherWithABearerHeaderIsAmbiguous(): void
    {
        $outcome = self::dispatch(
            AuthenticationResult::anonymous(),
            self::request('GET', '/api/v1/contents', ['Cookie' => '__Host-charta_session=' . str_repeat('a', 43), 'Authorization' => 'Bearer cvpat_' . str_repeat('a', 43)]),
        );

        self::assertSame(400, $outcome instanceof HttpProblem ? $outcome->status : 0);
        self::assertSame('identity.auth.ambiguous_credentials', self::code($outcome));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeMethods(): iterable
    {
        yield 'POST' => ['POST'];
        yield 'PUT' => ['PUT'];
        yield 'PATCH' => ['PATCH'];
        yield 'DELETE' => ['DELETE'];
    }
}
