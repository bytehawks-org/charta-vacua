<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Decides whether the `Origin` header of a request names an allowed site
 * (ADR-025 section 4: the second half of the CSRF defence).
 *
 * The allowed set is `http.allowed_origins` (exact origins). When that list is
 * empty, the only allowed origin is the one built from the request URI
 * (scheme, host and port). Behind a reverse proxy that rewrites the host or
 * the scheme, the request URI is not the public site: set `http.allowed_origins`
 * explicitly in that case. The header `null` and any malformed value are never allowed.
 *
 * Comparison is exact on the lower-case text; there is no suffix or wildcard match.
 */
final readonly class OriginPolicy
{
    /** Syntax of an origin: `scheme://host[:port]`, lower case, no path. */
    private const string PATTERN = '/\Ahttps?:\/\/(\[[0-9a-f:.]+\]|[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?)(?::[0-9]{1,5})?\z/D';

    /** @var list<string> */
    private array $allowed;

    /**
     * @param list<string> $allowedOrigins exact origins; each must pass {@see self::isValidOrigin()}
     *
     * @throws \InvalidArgumentException for an invalid entry
     */
    public function __construct(array $allowedOrigins = [])
    {
        $allowed = [];
        foreach ($allowedOrigins as $origin) {
            if (!self::isValidOrigin($origin)) {
                throw new \InvalidArgumentException('Invalid allowed origin.');
            }
            $allowed[] = $origin;
        }
        $this->allowed = $allowed;
    }

    /** True for `scheme://host[:port]` with `http` or `https`, lower case, no path, no `*`. */
    public static function isValidOrigin(string $origin): bool
    {
        return strlen($origin) <= 255 && preg_match(self::PATTERN, $origin) === 1;
    }

    public function hasOrigin(ServerRequestInterface $request): bool
    {
        return $request->hasHeader('Origin');
    }

    /**
     * True when the request has exactly one `Origin` header and it is allowed.
     */
    public function isAllowed(ServerRequestInterface $request): bool
    {
        $values = $request->getHeader('Origin');
        if (count($values) !== 1) {
            return false;
        }
        $origin = $values[0];
        if (!self::isValidOrigin($origin)) {
            return false;
        }
        if ($this->allowed !== []) {
            return in_array($origin, $this->allowed, true);
        }

        return hash_equals(self::requestOrigin($request), $origin);
    }

    /** Origin of the request URI, with the default port omitted. */
    public static function requestOrigin(ServerRequestInterface $request): string
    {
        $uri = $request->getUri();
        $scheme = strtolower($uri->getScheme());
        $host = strtolower($uri->getHost());
        $port = $uri->getPort();

        return $scheme . '://' . $host . ($port === null ? '' : ':' . $port);
    }
}
