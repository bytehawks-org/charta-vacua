<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Mfa;

/**
 * Generation and normalization of recovery codes (ADR-025 section 6).
 *
 * A code has {@see self::LENGTH} characters from a 32-character alphabet without the look-alikes `0`, `o`, `1` and `l`
 * (5 bits per character, 50 bits in total). It is shown as `xxxxx-xxxxx`. Input is normalized (dashes and
 * whitespace removed, lowercase) before it is checked, so a user can type it with or without the dash.
 */
final class RecoveryCodes
{
    public const int COUNT = 10;
    public const int LENGTH = 10;
    public const string ALPHABET = 'abcdefghijkmnpqrstuvwxyz23456789';

    private function __construct() {}

    /**
     * @return list<string> {@see self::COUNT} distinct normalized codes (no dash)
     */
    public static function generate(): array
    {
        $codes = [];
        while (count($codes) < self::COUNT) {
            $bytes = random_bytes(self::LENGTH);
            $code = '';
            for ($i = 0; $i < self::LENGTH; ++$i) {
                // The alphabet has 32 characters, so the mask gives a uniform pick.
                $code .= self::ALPHABET[ord($bytes[$i]) & 31];
            }
            $codes[$code] = $code;
        }

        return array_values($codes);
    }

    /** `abcde23456` becomes `abcde-23456`. */
    public static function format(string $code): string
    {
        return substr($code, 0, 5) . '-' . substr($code, 5);
    }

    /**
     * @return string|null the normalized code, or null when the input cannot be a recovery code
     */
    public static function normalize(#[\SensitiveParameter] string $input): ?string
    {
        if (strlen($input) > 64) {
            return null;
        }
        $code = strtolower(preg_replace('/[\s-]+/', '', $input) ?? '');

        return preg_match('/\A[' . self::ALPHABET . ']{' . self::LENGTH . '}\z/D', $code) === 1 ? $code : null;
    }
}
