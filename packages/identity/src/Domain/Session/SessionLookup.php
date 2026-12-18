<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Session;

/**
 * Result of validating a raw session token: a live session, an expired one (its row is gone), or none.
 */
final readonly class SessionLookup
{
    private function __construct(public ?Session $session, public bool $expired) {}

    public static function valid(Session $session): self
    {
        return new self($session, false);
    }

    public static function expired(): self
    {
        return new self(null, true);
    }

    public static function unknown(): self
    {
        return new self(null, false);
    }
}
