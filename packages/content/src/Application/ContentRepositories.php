<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Content\Domain\Content\ItemRepository;
use ChartaVacua\Content\Domain\Content\RevisionRepository;

/**
 * The repositories of one transaction.
 */
final readonly class ContentRepositories
{
    public function __construct(
        public ItemRepository $items,
        public RevisionRepository $revisions,
    ) {}
}
