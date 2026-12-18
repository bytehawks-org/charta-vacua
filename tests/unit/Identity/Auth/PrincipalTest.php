<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity\Auth;

use ChartaVacua\Http\RequestContext;
use ChartaVacua\I18n\LocaleTag;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Auth\PrincipalAccessor;
use ChartaVacua\Identity\Auth\PrincipalKind;
use ChartaVacua\Identity\Domain\User\UserId;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Principal::class)]
#[CoversClass(PrincipalAccessor::class)]
final class PrincipalTest extends TestCase
{
    private static function principal(PrincipalKind $kind = PrincipalKind::User, ?string $csrf = 'csrf-secret-value'): Principal
    {
        return new Principal($kind, UserId::generate(), 'editor', 'Editor', 'cred-1', new \DateTimeImmutable('2026-01-01T00:00:00Z'), true, $csrf);
    }

    #[Test]
    public function onlyAUserWithACsrfTokenIsASession(): void
    {
        self::assertTrue(self::principal()->isSession());
        self::assertFalse(self::principal(PrincipalKind::User, null)->isSession());
        self::assertFalse(self::principal(PrincipalKind::Token)->isSession());
        self::assertSame('csrf-secret-value', self::principal()->csrfToken());
    }

    #[Test]
    public function theCsrfTokenNeverShowsInDebugOutput(): void
    {
        $dump = print_r(self::principal(), true) . var_export(self::principal()->__debugInfo(), true);

        self::assertStringNotContainsString('csrf-secret-value', $dump);
    }

    #[Test]
    public function theAccessorReadsTheTypedPrincipalOrNull(): void
    {
        $principal = self::principal();
        $locale = LocaleTag::fromString('en');
        $with = (new ServerRequest('GET', '/'))->withAttribute(RequestContext::class, new RequestContext('abcd1234', $locale, $principal));
        $without = (new ServerRequest('GET', '/'))->withAttribute(RequestContext::class, new RequestContext('abcd1234', $locale, new \stdClass()));

        self::assertSame($principal, PrincipalAccessor::fromRequest($with));
        self::assertNull(PrincipalAccessor::fromRequest($without));
        self::assertNull(PrincipalAccessor::fromRequest(new ServerRequest('GET', '/')));
    }

    #[Test]
    public function aTokenPrincipalExposesItsPermissionListAndIsNotASession(): void
    {
        $token = new Principal(PrincipalKind::Token, UserId::generate(), 'editor', 'Editor', 'tid', new \DateTimeImmutable('2026-01-01T00:00:00Z'), true, null, ['content.item.read']);
        $unrestricted = new Principal(PrincipalKind::Token, UserId::generate(), 'editor', 'Editor', 'tid', new \DateTimeImmutable('2026-01-01T00:00:00Z'), true);

        self::assertSame(['content.item.read'], $token->tokenPermissions);
        self::assertNull($unrestricted->tokenPermissions);
        self::assertNull(self::principal()->tokenPermissions);
        self::assertFalse($token->isSession());
        self::assertTrue($token->mfaSatisfied);
    }
}
