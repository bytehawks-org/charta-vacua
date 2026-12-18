<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Token;

/**
 * Generation, format check and hashing of personal access token strings (ADR-025 section 5).
 *
 * A token is `cvpat_` plus 43 base64url characters (32 random bytes, no padding). The format is checked strictly
 * before any database lookup, so a malformed value is refused without a query. Only the SHA-256 of the full
 * string is stored, so a database read does not give a usable token; the first 12 characters are kept in clear
 * to identify a token in a list.
 */
final class TokenSecret
{
    public const string PREFIX = 'cvpat_';
    public const int PREFIX_LENGTH = 12;

    private const string FORMAT = '/\Acvpat_[A-Za-z0-9_-]{43}\z/D';

    private function __construct() {}

    /** A new token string. It is shown once and never stored. */
    public static function generate(): string
    {
        return self::PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function isWellFormed(#[\SensitiveParameter] string $token): bool
    {
        return preg_match(self::FORMAT, $token) === 1;
    }

    /** SHA-256 of the full token string, 32 raw bytes. */
    public static function hash(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token, true);
    }

    /** The identification prefix: the first 12 characters. */
    public static function prefix(#[\SensitiveParameter] string $token): string
    {
        return substr($token, 0, self::PREFIX_LENGTH);
    }
}
