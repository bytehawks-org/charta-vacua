<?php

declare(strict_types=1);

namespace ChartaVacua\Database;

use ChartaVacua\Kernel\Error\ErrorCode;

/**
 * Stable error codes of the migrator (ADR-023 section 6).
 *
 * The enum lives next to {@see DatabaseErrorCode}. The messages are in the
 * `charta/core` catalogs under the key derived from the code.
 */
enum MigrationErrorCode: string implements ErrorCode
{
    case ChecksumMismatch = 'database.migration.checksum_mismatch';
    case VersionGap = 'database.migration.version_gap';
    case InvalidFileName = 'database.migration.invalid_file_name';
    case InvalidDirective = 'database.migration.invalid_directive';
    case Locked = 'database.migration.locked';
    case DestructiveNotConfirmed = 'database.migration.destructive_not_confirmed';
    case Interrupted = 'database.migration.interrupted';
    case FileMissing = 'database.migration.file_missing';
    case StepFailed = 'database.migration.step_failed';
    case UnreadableFile = 'database.migration.unreadable_file';

    public function owner(): string
    {
        return 'charta/core';
    }
}
