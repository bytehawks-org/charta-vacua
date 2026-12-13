<?php

declare(strict_types=1);

namespace ChartaVacua\Database;

use ChartaVacua\Kernel\Error\KernelException;

/**
 * Raised by the migrator.
 *
 * The context holds the owner, the version and, for a failed step, the
 * SQLSTATE. It never holds SQL text, a file path or a value.
 */
final class MigrationException extends KernelException
{
    /**
     * @param array<string, scalar|null> $context safe, structural diagnostics only
     */
    public function __construct(
        public readonly MigrationErrorCode $migrationCode,
        string $message,
        array $context = [],
    ) {
        parent::__construct($migrationCode, $message, $context);
    }
}
