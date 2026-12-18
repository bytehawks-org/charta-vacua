<?php

declare(strict_types=1);

namespace ChartaVacua\Database\Audit;

use ChartaVacua\Database\Uuid;

/**
 * Filters and paging of one read of an audit source.
 *
 * Every source applies the same filters. `$cursor` selects entries strictly older than the cursor position in the
 * order `(occurred_at DESC, id DESC)`. `$from` and `$to` are inclusive.
 */
final readonly class AuditQuery
{
    public function __construct(
        public int $limit,
        public ?AuditCursor $cursor = null,
        public ?Uuid $actorId = null,
        public ?string $resourceType = null,
        public ?string $resourceId = null,
        public ?string $action = null,
        public ?\DateTimeImmutable $from = null,
        public ?\DateTimeImmutable $to = null,
    ) {
        if ($limit < 1) {
            throw new \InvalidArgumentException('The audit page size must be positive.');
        }
        if ($resourceId !== null && $resourceType === null) {
            throw new \InvalidArgumentException('A resource id filter needs a resource type.');
        }
    }

    /** The same query with another page size. */
    public function withLimit(int $limit): self
    {
        return new self($limit, $this->cursor, $this->actorId, $this->resourceType, $this->resourceId, $this->action, $this->from, $this->to);
    }
}
