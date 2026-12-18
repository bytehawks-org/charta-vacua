<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity\Presentation;

use ChartaVacua\Identity\Presentation\Http\SessionCookie;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SessionCookie::class)]
final class SessionCookieTest extends TestCase
{
    #[Test]
    public function theIssuedCookieIsHostPrefixedAndHardened(): void
    {
        $cookie = SessionCookie::issue('abc');

        self::assertSame('__Host-charta_session=abc; Path=/; Secure; HttpOnly; SameSite=Lax', $cookie);
        self::assertStringNotContainsString('Domain', $cookie);
    }

    #[Test]
    public function theExpiringCookieKeepsTheSameAttributesAndClearsTheValue(): void
    {
        $cookie = SessionCookie::expire();

        self::assertStringStartsWith('__Host-charta_session=;', $cookie);
        self::assertStringContainsString('Max-Age=0', $cookie);
        self::assertStringContainsString('Expires=Thu, 01 Jan 1970', $cookie);
        foreach (['Path=/', 'Secure', 'HttpOnly', 'SameSite=Lax'] as $attribute) {
            self::assertStringContainsString($attribute, $cookie);
        }
    }

    #[Test]
    public function theTokenIsReadFromParsedCookiesOrFromTheHeader(): void
    {
        $parsed = (new ServerRequest('GET', '/'))->withCookieParams([SessionCookie::NAME => 'tok1']);
        $header = new ServerRequest('GET', '/', ['Cookie' => 'a=b; __Host-charta_session=tok2; c=d']);

        self::assertSame('tok1', SessionCookie::read($parsed));
        self::assertSame('tok2', SessionCookie::read($header));
    }

    #[Test]
    public function missingOrEmptyOrLookalikeCookiesGiveNull(): void
    {
        self::assertNull(SessionCookie::read(new ServerRequest('GET', '/')));
        self::assertNull(SessionCookie::read(new ServerRequest('GET', '/', ['Cookie' => '__Host-charta_session='])));
        self::assertNull(SessionCookie::read(new ServerRequest('GET', '/', ['Cookie' => 'x__Host-charta_session=v'])));
    }
}
