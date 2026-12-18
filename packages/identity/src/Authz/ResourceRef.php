<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Authz;

use ChartaVacua\Identity\Domain\User\UserId;

/**
 * The resource a permission check is about (ADR-026 section 3). The owner is given only when ownership
 * matters; with no owner, an `_own` permission never applies.
 */
final readonly class ResourceRef
{
    public function __construct(
        public string $type,
        public string $id,
        public ?UserId $ownerUserId = null,
    ) {}
}
