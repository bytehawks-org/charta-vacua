<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\User;

use ChartaVacua\Database\Uuid;

/**
 * Identifier of a user: a UUIDv7 (GR-008). Other modules store it as a plain UUID without a foreign key (ADR-012).
 */
final readonly class UserId implements \Stringable
{
    private function __construct(public Uuid $uuid) {}

    public static function generate(): self
    {
        return new self(Uuid::generate());
    }

    public static function tryFromString(string $text): ?self
    {
        $uuid = Uuid::tryParse($text);

        return $uuid === null ? null : new self($uuid);
    }

    public static function fromUuid(Uuid $uuid): self
    {
        return new self($uuid);
    }

    public function equals(self $other): bool
    {
        return $this->uuid->equals($other->uuid);
    }

    public function toString(): string
    {
        return $this->uuid->toString();
    }

    public function __toString(): string
    {
        return $this->uuid->toString();
    }
}
