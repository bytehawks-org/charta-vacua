<?php

declare(strict_types=1);

namespace ChartaVacua\Database\Audit;

/**
 * Outcome of an audited action (ADR-026 section 4).
 */
enum AuditOutcome: string
{
    case Success = 'success';
    case Denied = 'denied';
    case Failure = 'failure';
}
