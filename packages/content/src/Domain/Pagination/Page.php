<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Domain\Pagination;

/**
 * One page of a list and the cursor of the next page.
 *
 * @template T
 */
final readonly class Page
{
    /**
     * @param list<T> $items
     * @param string|null $nextCursor opaque; null on the last page
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
