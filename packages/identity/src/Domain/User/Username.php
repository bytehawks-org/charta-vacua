<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\User;

use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;

/**
 * Username: `[a-z0-9._-]{3,64}`, stored lowercase (ADR-025 section 2).
 *
 * ASCII letters of the input are lowercased, so a login or a CLI argument is
 * case-insensitive. A username is personal data: it never goes into an error context.
 */
final readonly class Username implements \Stringable
{
    private const string PATTERN = '/\A[a-z0-9._-]{3,64}\z/D';

    private function __construct(public string $value) {}

    /**
     * @throws IdentityException `identity.user.invalid_username`
     */
    public static function of(string $text): self
    {
        $value = strtr($text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
        if (preg_match(self::PATTERN, $value) !== 1) {
            throw new IdentityException(IdentityErrorCode::UserInvalidUsername, 'The username is not valid.');
        }

        return new self($value);
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
