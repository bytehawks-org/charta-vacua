<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Document;

/**
 * URL allowlist for `core/link` (ADR-006): schemes `https`, `http` and `mailto`,
 * and relative references. Everything else is rejected, including
 * `javascript:`, `data:`, `vbscript:`, protocol-relative `//host` and any
 * string with control characters, spaces or backslashes (browsers strip or
 * rewrite them, which can hide a scheme).
 */
final class UrlPolicy
{
    private const array SCHEMES = ['https', 'http', 'mailto'];

    public static function isAllowed(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1) {
            return false;
        }
        if (str_starts_with($url, '//')) {
            return false;
        }
        if (preg_match('/\A([A-Za-z][A-Za-z0-9+.\-]*):/', $url, $m) === 1) {
            return in_array(strtolower($m[1]), self::SCHEMES, true);
        }
        // No scheme: a colon before the first "/", "?" or "#" would still be read as a scheme by some parsers.
        $firstDelimiter = strcspn($url, '/?#');

        return !str_contains(substr($url, 0, $firstDelimiter), ':');
    }
}
