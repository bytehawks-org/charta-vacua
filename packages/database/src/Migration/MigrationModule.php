<?php

declare(strict_types=1);

namespace ChartaVacua\Database\Migration;

/**
 * A module that owns migrations: its ID, the root directory and the IDs it
 * requires. The files are read from `<root>/migrations/pgsql/`.
 */
final readonly class MigrationModule
{
    public const string ENGINE_DIRECTORY = 'migrations/pgsql';

    /**
     * @param string $id module ID, used as the journal owner
     * @param string $root absolute path of the module root
     * @param list<string> $requires IDs of modules that must migrate first
     */
    public function __construct(
        public string $id,
        public string $root,
        public array $requires = [],
    ) {}

    public function directory(): string
    {
        return rtrim($this->root, '/') . '/' . self::ENGINE_DIRECTORY;
    }
}
