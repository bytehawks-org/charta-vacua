<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity\Auth;

use ChartaVacua\Identity\Auth\AuthenticationResult;
use ChartaVacua\Identity\Auth\Authenticator;
use ChartaVacua\Identity\Auth\ChainAuthenticator;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Auth\PrincipalKind;
use ChartaVacua\Identity\Domain\User\UserId;
use ChartaVacua\Identity\IdentityErrorCode;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

#[CoversClass(ChainAuthenticator::class)]
final class ChainAuthenticatorTest extends TestCase
{
    private static function fixed(AuthenticationResult $result): Authenticator
    {
        return new readonly class ($result) implements Authenticator {
            public function __construct(private AuthenticationResult $result) {}

            public function authenticate(ServerRequestInterface $request): AuthenticationResult
            {
                return $this->result;
            }
        };
    }

    private static function principal(): Principal
    {
        return new Principal(PrincipalKind::Token, UserId::generate(), 'editor', 'Editor', 'tid', new \DateTimeImmutable('2026-01-01T00:00:00Z'), true, null, null);
    }

    #[Test]
    public function theFirstNonAnonymousAnswerDecides(): void
    {
        $principal = self::principal();
        $chain = new ChainAuthenticator([
            self::fixed(AuthenticationResult::anonymous()),
            self::fixed(AuthenticationResult::authenticated($principal)),
            self::fixed(AuthenticationResult::failed(IdentityErrorCode::TokenInvalid)),
        ]);

        self::assertSame($principal, $chain->authenticate(new ServerRequest('GET', '/'))->principal);
    }

    #[Test]
    public function aFailureStopsTheChain(): void
    {
        $chain = new ChainAuthenticator([
            self::fixed(AuthenticationResult::failed(IdentityErrorCode::TokenInvalid)),
            self::fixed(AuthenticationResult::authenticated(self::principal())),
        ]);
        $result = $chain->authenticate(new ServerRequest('GET', '/'));

        self::assertNull($result->principal);
        self::assertSame(IdentityErrorCode::TokenInvalid, $result->failure);
    }

    #[Test]
    public function allAnonymousAnswersGiveAnonymousAndAnEmptyChainToo(): void
    {
        $chain = new ChainAuthenticator([self::fixed(AuthenticationResult::anonymous())]);

        self::assertNull($chain->authenticate(new ServerRequest('GET', '/'))->principal);
        self::assertNull($chain->authenticate(new ServerRequest('GET', '/'))->failure);
        self::assertNull((new ChainAuthenticator([]))->authenticate(new ServerRequest('GET', '/'))->failure);
    }
}
