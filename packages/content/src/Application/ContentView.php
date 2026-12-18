<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Content\Domain\Content\ContentItem;
use ChartaVacua\Content\Domain\Content\Revision;
use ChartaVacua\Content\Domain\Content\RevisionKind;

/**
 * An item with one revision, as one consistent read. `$kind` says which revision it is (ADR-027 section 4): a reader that
 * may not see drafts gets the published revision, everybody else the current one (a preview may name another).
 */
final readonly class ContentView
{
    public function __construct(
        public ContentItem $item,
        public Revision $revision,
        public RevisionKind $kind = RevisionKind::Current,
    ) {}

    /** True when the view may show draft information (the current revision pointer, the derived state, the publisher). */
    public function draftVisible(): bool
    {
        return $this->kind !== RevisionKind::Published;
    }
}
