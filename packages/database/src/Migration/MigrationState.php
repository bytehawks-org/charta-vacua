<?php

declare(strict_types=1);

namespace ChartaVacua\Database\Migration;

/**
 * State of one migration file against the journal.
 */
enum MigrationState: string
{
    /** Journal row `succeeded` and the checksum matches. */
    case Applied = 'applied';

    /** No journal row, or a `failed` row (the failed statement was rolled back). */
    case Pending = 'pending';

    /** Journal row `started` without `succeeded`: an interrupted no-transaction step. */
    case Interrupted = 'interrupted';

    /** Journal row `succeeded` and the file changed since. */
    case ChecksumMismatch = 'checksum_mismatch';
}
