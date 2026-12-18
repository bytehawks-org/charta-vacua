<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Content\Domain\Content\ContentItem;

/**
 * One row of a listing: the item and whether the principal may read its draft state. When false, the principal sees
 * a published item and nothing of the current revision (ADR-027 section 4).
 */
final readonly class ListedItem
{
    public function __construct(
        public ContentItem $item,
        public bool $draftVisible,
    ) {}
}
