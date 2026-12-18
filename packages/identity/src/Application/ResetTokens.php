<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

/**
 * Format and hashing of reset tokens, shared by issue and redeem.
 */
final class ResetTokens
{
    /** Number of random bytes of a raw token. */
    public const int BYTES = 32;

    /** Validity of a token, in seconds (ADR-025 section 2: one hour). */
    public const int LIFETIME_SECONDS = 3600;

    /** Length of the base64url text of 32 bytes without padding. */
    private const string FORMAT = '/\A[A-Za-z0-9_-]{43}\z/D';

    private function __construct() {}

    /** A new raw token: 32 random bytes as base64url without padding. */
    public static function generate(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(self::BYTES)), '+/', '-_'), '=');
    }

    public static function hasValidFormat(string $raw): bool
    {
        return preg_match(self::FORMAT, $raw) === 1;
    }

    /** SHA-256 of the raw token as 32 raw bytes. The token has full entropy, so a fast hash is enough. */
    public static function hash(#[\SensitiveParameter] string $raw): string
    {
        return hash('sha256', $raw, true);
    }
}
