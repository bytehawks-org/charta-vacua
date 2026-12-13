<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Module;

/**
 * Parsed and validated manifest v1 (`module.json`).
 *
 * Holding a Manifest proves the document is well formed. It does not prove
 * that the entrypoint class exists: discovery never loads module code.
 */
final readonly class Manifest
{
    /**
     * @param string $version SemVer 2.0.0 string, validated strictly
     * @param class-string|string $entrypoint FQCN, syntax checked only, never autoloaded
     * @param array<string, string> $requires module ID => Composer version constraint
     */
    public function __construct(
        public ModuleId $id,
        public string $version,
        public ModuleKind $kind,
        public string $entrypoint,
        public array $requires = [],
    ) {}
}
