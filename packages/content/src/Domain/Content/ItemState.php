<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Domain\Content;

/**
 * The state of an item, derived from its revision pointers (ADR-027 section 1).
 */
enum ItemState: string
{
    case Draft = 'draft';
    case Published = 'published';
    case PublishedWithChanges = 'published_with_changes';
}
