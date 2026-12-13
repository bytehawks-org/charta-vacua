<?php

declare(strict_types=1);

namespace ChartaVacua\I18n;

/**
 * Message key local to an owner (ADR-021 section 1): dot-separated groups of
 * `[a-z0-9_]+`, at most 128 bytes. Example: `cli.component.enabled`.
 */
final readonly class MessageKey implements \Stringable
{
    public const int MAX_LENGTH = 128;

    private const string PATTERN = '/\A[a-z0-9_]+(?:\.[a-z0-9_]+)*\z/D';

    /**
     * @throws \InvalidArgumentException when the value is not a valid key
     */
    public function __construct(public string $value)
    {
        if (!self::isValid($value)) {
            throw new \InvalidArgumentException('Invalid message key.');
        }
    }

    public static function tryFrom(string $value): ?self
    {
        return self::isValid($value) ? new self($value) : null;
    }

    public static function isValid(string $value): bool
    {
        return strlen($value) <= self::MAX_LENGTH && preg_match(self::PATTERN, $value) === 1;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
