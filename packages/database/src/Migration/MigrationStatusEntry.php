<?php

declare(strict_types=1);

namespace ChartaVacua\Database\Migration;

/**
 * One line of `migrate:status`.
 */
final readonly class MigrationStatusEntry
{
    public function __construct(
        public string $owner,
        public int $version,
        public string $name,
        public MigrationState $state,
        public bool $destructive,
        public bool $noTransaction,
    ) {}
}
