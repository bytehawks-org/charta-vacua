<?php

declare(strict_types=1);

namespace ChartaVacua\Database\Migration;

/**
 * One parsed migration file. Immutable.
 */
final readonly class MigrationFile
{
    /**
     * @param string $owner module ID
     * @param int $version 1-based version taken from the file name
     * @param string $checksum SHA-256 of the file bytes, lowercase hex
     */
    public function __construct(
        public string $owner,
        public int $version,
        public string $name,
        public string $checksum,
        #[\SensitiveParameter]
        public string $sql,
        public bool $noTransaction,
        public bool $destructive,
    ) {}
}
