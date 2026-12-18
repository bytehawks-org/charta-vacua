<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\User;

use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;

/**
 * Email address, stored lowercase so that uniqueness is case-insensitive.
 * Personal data: it never goes into an error context.
 */
final readonly class Email implements \Stringable
{
    private const int MAX_LENGTH = 254;

    private function __construct(public string $value) {}

    /**
     * @throws IdentityException `identity.user.invalid_email`
     */
    public static function of(string $text): self
    {
        $value = mb_strtolower($text, 'UTF-8');
        if ($value === '' || strlen($value) > self::MAX_LENGTH || !mb_check_encoding($value, 'UTF-8') || filter_var($value, \FILTER_VALIDATE_EMAIL) === false) {
            throw new IdentityException(IdentityErrorCode::UserInvalidEmail, 'The email address is not valid.');
        }

        return new self($value);
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
