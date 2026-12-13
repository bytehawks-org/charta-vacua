<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Content\Domain\Content\ContentItem;
use ChartaVacua\Content\Domain\Content\Revision;

/**
 * An item with its current revision, as one consistent read.
 */
final readonly class ContentView
{
    public function __construct(
        public ContentItem $item,
        public Revision $revision,
    ) {}
}
