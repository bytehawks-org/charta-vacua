<?php

declare(strict_types=1);

namespace ChartaVacua\Database\Migration;

use ChartaVacua\Kernel\Module\DependencyResolver;

/**
 * Orders the modules for migration: dependencies first, then `charta/core`
 * first, then ID ascending (the Kahn rule of ADR-020 section 5). Pure.
 *
 * A required ID that is not in the list is ignored (the module loader already
 * excludes modules with a missing dependency). A cycle cannot be ordered; the
 * remaining modules are then appended by ID, because the loader rejects cycles
 * before any migration runs.
 */
final class MigrationOrder
{
    /**
     * @param list<MigrationModule> $modules
     *
     * @return list<MigrationModule>
     */
    public static function sort(array $modules): array
    {
        $byId = [];
        foreach ($modules as $module) {
            $byId[$module->id] = $module;
        }
        ksort($byId, SORT_STRING);

        $ordered = [];
        while ($byId !== []) {
            $ready = [];
            foreach ($byId as $id => $module) {
                $pending = array_filter($module->requires, static fn(string $r): bool => isset($byId[$r]) && $r !== $id);
                if ($pending === []) {
                    $ready[] = $id;
                }
            }
            if ($ready === []) {
                $ready = array_keys($byId);
            }
            usort($ready, static fn(string $a, string $b): int => [$a !== DependencyResolver::KERNEL_ID, $a] <=> [$b !== DependencyResolver::KERNEL_ID, $b]);
            $next = $ready[0];
            $ordered[] = $byId[$next];
            unset($byId[$next]);
        }

        return $ordered;
    }
}
