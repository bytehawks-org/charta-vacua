<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Http;

use Psr\Http\Message\ServerRequestInterface;

/**
 * The session cookie (ADR-025 section 3): `__Host-charta_session`.
 *
 * The `__Host-` prefix makes a browser accept the cookie only with `Secure`, `Path=/` and no `Domain`, so a
 * sibling subdomain cannot set or overwrite it. Attributes: `Secure; HttpOnly; SameSite=Lax; Path=/`. It is a
 * browser-session cookie (no `Expires`): the server enforces the lifetimes. Logout sends the same
 * attributes with `Max-Age=0`.
 */
final class SessionCookie
{
    public const string NAME = '__Host-charta_session';

    private const string ATTRIBUTES = 'Path=/; Secure; HttpOnly; SameSite=Lax';

    private function __construct() {}

    /** Value of the `Set-Cookie` header that stores a session token. */
    public static function issue(#[\SensitiveParameter] string $token): string
    {
        return self::NAME . '=' . $token . '; ' . self::ATTRIBUTES;
    }

    /** Value of the `Set-Cookie` header that makes the browser delete the cookie. */
    public static function expire(): string
    {
        return self::NAME . '=; Max-Age=0; Expires=Thu, 01 Jan 1970 00:00:00 GMT; ' . self::ATTRIBUTES;
    }

    /**
     * The raw session token of a request, or null. The parsed cookie parameters win; the `Cookie` header is
     * the fallback for a request that was built without them.
     */
    public static function read(ServerRequestInterface $request): ?string
    {
        $params = $request->getCookieParams();
        if (isset($params[self::NAME]) && is_string($params[self::NAME]) && $params[self::NAME] !== '') {
            return $params[self::NAME];
        }
        foreach ($request->getHeader('Cookie') as $line) {
            foreach (explode(';', $line) as $pair) {
                $parts = explode('=', trim($pair), 2);
                if (count($parts) === 2 && $parts[0] === self::NAME && $parts[1] !== '') {
                    return $parts[1];
                }
            }
        }

        return null;
    }
}
