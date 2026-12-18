<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Password;

use ChartaVacua\Identity\IdentityErrorCode;

/**
 * Password policy of ADR-025 section 2 (NIST SP 800-63B): at least 12
 * characters, at most 1,024 bytes (bounds the hashing cost), valid UTF-8,
 * different from the username. No composition rules.
 */
final class PasswordPolicy
{
    public const int MIN_CHARACTERS = 12;
    public const int MAX_BYTES = 1024;

    /**
     * Returns every violated rule. An empty list means the password is acceptable.
     * Invalid UTF-8 is reported alone: character-based rules do not apply to it.
     *
     * @return list<IdentityErrorCode> field error codes, in a fixed order
     */
    public function violations(#[\SensitiveParameter] string $password, string $username): array
    {
        $violations = [];
        if (strlen($password) > self::MAX_BYTES) {
            $violations[] = IdentityErrorCode::PasswordTooLong;
        }
        if (!mb_check_encoding($password, 'UTF-8')) {
            $violations[] = IdentityErrorCode::PasswordInvalidEncoding;

            return $violations;
        }
        if (mb_strlen($password, 'UTF-8') < self::MIN_CHARACTERS) {
            $violations[] = IdentityErrorCode::PasswordTooShort;
        }
        if (mb_strtolower($password, 'UTF-8') === mb_strtolower($username, 'UTF-8')) {
            $violations[] = IdentityErrorCode::PasswordEqualsUsername;
        }

        return $violations;
    }
}
