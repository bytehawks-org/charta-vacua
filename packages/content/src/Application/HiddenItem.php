<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Identity\Authz\AccessDenied;

/**
 * Internal signal of {@see ContentAccess}: the principal may not read the item, so the caller answers "not found" (404)
 * and not "denied" (403), which would confirm that the item exists (ADR-026 section 3). {@see ContentAccess::guard()} records the denial and
 * converts this signal; it never leaves the application layer.
 *
 * @internal
 */
final class HiddenItem extends \RuntimeException
{
    public function __construct(public readonly AccessDenied $denial)
    {
        parent::__construct('The content item is not readable for the principal.');
    }
}
