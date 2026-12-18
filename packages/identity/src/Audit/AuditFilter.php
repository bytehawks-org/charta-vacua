<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Audit;

use ChartaVacua\Database\Uuid;

/**
 * Filters of one read of the merged audit log. Every member is optional; the text of `cursor` is opaque.
 */
final readonly class AuditFilter
{
    public function __construct(
        public ?string $owner = null,
        public ?Uuid $actorId = null,
        public ?string $resourceType = null,
        public ?string $resourceId = null,
        public ?string $action = null,
        public ?\DateTimeImmutable $from = null,
        public ?\DateTimeImmutable $to = null,
        public ?int $limit = null,
        public ?string $cursor = null,
    ) {}
}
