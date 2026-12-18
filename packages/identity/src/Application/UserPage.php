<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

/**
 * One page of users. `nextCursor` is opaque and set only when another page may exist.
 */
final readonly class UserPage
{
    /**
     * @param list<UserView> $items
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
