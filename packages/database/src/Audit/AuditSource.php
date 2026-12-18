<?php

declare(strict_types=1);

namespace ChartaVacua\Database\Audit;

/**
 * Read side of the audit table of one owner. A module contributes one source to the registry `audit.sources`
 * (ADR-026 section 4); the merged reader combines the sources.
 */
interface AuditSource
{
    /** The module ID that owns the table, for example `charta/identity`. */
    public function owner(): string;

    /**
     * At most `$q->limit` entries that match the filters and follow the cursor, ordered by (occurredAt desc, id desc).
     *
     * @return list<AuditEntry>
     */
    public function page(AuditQuery $q): array;
}
