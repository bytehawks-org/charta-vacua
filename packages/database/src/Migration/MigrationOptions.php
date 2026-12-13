<?php

declare(strict_types=1);

namespace ChartaVacua\Database\Migration;

/**
 * Operator choices for one `migrate` run.
 */
final readonly class MigrationOptions
{
    /**
     * @param bool $allowDestructive `--allow-destructive`
     * @param bool $backupVerified `--backup-verified`: the operator confirms a verified backup (ADR-004)
     * @param bool $retryInterrupted `--retry-interrupted`: run again a no-transaction step that was interrupted
     */
    public function __construct(
        public bool $allowDestructive = false,
        public bool $backupVerified = false,
        public bool $retryInterrupted = false,
    ) {}

    public function destructiveConfirmed(): bool
    {
        return $this->allowDestructive && $this->backupVerified;
    }
}
