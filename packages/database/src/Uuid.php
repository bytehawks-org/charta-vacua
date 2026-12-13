<?php

declare(strict_types=1);

namespace ChartaVacua\Database;

use Symfony\Component\Uid\Uuid as SymfonyUuid;

/**
 * UUID value object (ADR-011, ADR-023 section 5).
 *
 * It wraps `symfony/uid`, so domain code never depends on the library type.
 * The only text form is the canonical lowercase one (8-4-4-4-12). PostgreSQL
 * columns use the `uuid` type and receive this text as a bound parameter.
 */
final readonly class Uuid implements \Stringable
{
    private const string CANONICAL = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    private function __construct(private string $value) {}

    /** Generates a UUIDv7 (time-ordered). */
    public static function generate(): self
    {
        return new self(SymfonyUuid::v7()->toRfc4122());
    }

    /**
     * Parses the canonical lowercase text. Uppercase, braces, URNs and the
     * compact form are rejected: one value has one text.
     *
     * @throws \InvalidArgumentException when the text is not canonical
     */
    public static function parse(string $text): self
    {
        return self::tryParse($text) ?? throw new \InvalidArgumentException('The text is not a canonical lowercase UUID.');
    }

    public static function tryParse(string $text): ?self
    {
        return preg_match(self::CANONICAL, $text) === 1 && SymfonyUuid::isValid($text) ? new self($text) : null;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function toString(): string
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
