<?php

declare(strict_types=1);

namespace ChartaVacua\Database;

use ChartaVacua\Kernel\Error\ErrorCode;

/**
 * Stable, language-independent database error codes (ADR-023).
 *
 * Configuration problems do not have a code here: they use the existing
 * configuration error path (`InvalidConfiguration`).
 */
enum DatabaseErrorCode: string implements ErrorCode
{
    case ConnectionFailed = 'database.connection_failed';
    case UnsupportedVersion = 'database.unsupported_version';
    case QueryFailed = 'database.query_failed';
    case IntegrityViolation = 'database.integrity_violation';
    case SerializationFailure = 'database.serialization_failure';
    case Deadlock = 'database.deadlock';
    case StatementTimeout = 'database.statement_timeout';
    case InvalidParameter = 'database.invalid_parameter';
    case InvalidIdentifier = 'database.invalid_identifier';
    case TransactionOutcomeUnknown = 'database.transaction.outcome_unknown';
    case TransactionAlreadyActive = 'database.transaction.already_active';

    public function owner(): string
    {
        return 'charta/core';
    }
}
