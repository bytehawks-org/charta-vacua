<?php

declare(strict_types=1);

namespace ChartaVacua\Database\Audit;

use ChartaVacua\Kernel\Registry\RegistrySet;

/**
 * The audit sources of the active modules, built once from the frozen `audit.sources` registry (ADR-026 section 4).
 *
 * A module contributes `contribute('audit.sources', '<key>', AuditSource)`. The registry holds entries of active
 * modules only. A bad contribution never breaks the application (GR-012): a value that is not an {@see AuditSource},
 * or a second source of an owner that already has one, is skipped and reported to `$onRejected` with the full key and
 * a reason (`invalid`, `duplicate`). The first source of an owner wins.
 */
final class AuditSourceRegistry
{
    public const string REGISTRY = 'audit.sources';

    /** @param array<string, AuditSource> $sources owner => source */
    private function __construct(private readonly array $sources) {}

    /** Defines the registry. Call it before the kernel registers modules. */
    public static function define(RegistrySet $registries): void
    {
        $registries->define(self::REGISTRY);
    }

    /**
     * @param \Closure(string, string): void|null $onRejected
     */
    public static function build(RegistrySet $registries, ?\Closure $onRejected = null): self
    {
        $sources = [];
        foreach ($registries->entries(self::REGISTRY) as $fullKey => $value) {
            if (!$value instanceof AuditSource) {
                $onRejected?->__invoke($fullKey, 'invalid');
                continue;
            }
            if (isset($sources[$value->owner()])) {
                $onRejected?->__invoke($fullKey, 'duplicate');
                continue;
            }
            $sources[$value->owner()] = $value;
        }

        return new self($sources);
    }

    /**
     * @param list<AuditSource> $sources tests and tools
     */
    public static function of(array $sources): self
    {
        $map = [];
        foreach ($sources as $source) {
            $map[$source->owner()] ??= $source;
        }

        return new self($map);
    }

    /**
     * @return array<string, AuditSource> owner => source, in contribution order
     */
    public function sources(): array
    {
        return $this->sources;
    }
}
