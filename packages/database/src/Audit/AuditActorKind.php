<?php

declare(strict_types=1);

namespace ChartaVacua\Database\Audit;

/**
 * Kind of the actor of an audit entry (ADR-026 section 4). The values are stored as text and
 * checked by the CHECK constraint of the common audit schema.
 */
enum AuditActorKind: string
{
    case User = 'user';
    case Token = 'token';
    case Cli = 'cli';
    case System = 'system';
}
