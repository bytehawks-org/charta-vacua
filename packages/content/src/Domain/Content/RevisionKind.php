<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Domain\Content;

/**
 * Which revision of an item a response carries (ADR-027 section 4).
 *
 * `Historic` is an older revision that is neither the current nor the published one (preview with `?revision=n`).
 */
enum RevisionKind: string
{
    case Published = 'published';
    case Current = 'current';
    case Historic = 'historic';
}
