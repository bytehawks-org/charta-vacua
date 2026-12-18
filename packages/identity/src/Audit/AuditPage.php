<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Audit;

use ChartaVacua\Database\Audit\AuditEntry;

/**
 * One page of the merged audit log. Each entry is paired with the owner of its source.
 */
final readonly class AuditPage
{
    /**
     * @param list<array{owner: string, entry: AuditEntry}> $items newest first
     * @param string|null $nextCursor opaque; null on the last page
     */
    public function __construct(public array $items, public ?string $nextCursor) {}
}
