<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Module;

use Composer\Semver\Semver;

/**
 * Deterministic dependency resolution (ADR-020 section 5).
 *
 * Pure: it reads manifests only. It performs no I/O, loads no class and keeps
 * no state. The same set of inputs gives the same result in any input order.
 *
 * Steps: (1) duplicates, (2) direct issues per module, (3) transitive
 * exclusion, (4) cycles, (5) Kahn ordering with core first, then ID ascending.
 * A module that is in `$unavailable` is neither ordered nor listed as excluded;
 * its dependents get `dependency_unavailable`.
 */
final class DependencyResolver
{
    public const string KERNEL_ID = 'charta/core';

    /**
     * @param list<Manifest> $manifests
     * @param list<string> $coreIds IDs of core modules (from the composition root)
     * @param string $kernelVersion version that `charta/core` constraints are checked against
     * @param list<string> $unavailable IDs that cannot be loaded (Disabled, Failed, Incompatible, Uninstalled)
     *
     * @throws ModuleResolutionFailed when a core ID is duplicated or a core module cannot be loaded
     */
    public function resolve(array $manifests, array $coreIds, string $kernelVersion, array $unavailable = []): Resolution
    {
        $core = array_fill_keys($coreIds, true);
        $off = array_fill_keys($unavailable, true);

        $byId = [];
        foreach ($manifests as $manifest) {
            $byId[$manifest->id->value][] = $manifest;
        }
        ksort($byId, SORT_STRING);

        $duplicateCore = [];
        /** @var array<string, ResolutionIssue> $excluded */
        $excluded = [];
        /** @var array<string, Manifest> $nodes */
        $nodes = [];
        foreach ($byId as $id => $list) {
            if (count($list) > 1) {
                if (isset($core[$id])) {
                    $duplicateCore[$id] = 'duplicate_core';
                } else {
                    $excluded[$id] = new ResolutionIssue(ResolutionCode::DuplicateId, [$id]);
                }
            } elseif (!isset($off[$id])) {
                $nodes[$id] = $list[0];
            }
        }
        if ($duplicateCore !== []) {
            throw new ModuleResolutionFailed(ModuleErrorCode::DuplicateCore, $duplicateCore);
        }
        $unavailableCore = [];
        foreach (array_keys($core) as $id) {
            if (isset($off[$id], $byId[$id])) {
                $unavailableCore[$id] = 'unavailable';
            }
        }
        if ($unavailableCore !== []) {
            ksort($unavailableCore, SORT_STRING);
            $this->fail($unavailableCore);
        }

        foreach ($nodes as $id => $manifest) {
            $issue = $this->directIssue($manifest, $nodes, $byId, $off, $core, $kernelVersion);
            if ($issue !== null) {
                $excluded[$id] = $issue;
            }
        }

        $this->propagate($nodes, $excluded);
        $this->markCycles($nodes, $excluded);
        ksort($excluded, SORT_STRING);

        $failedCore = [];
        foreach ($excluded as $id => $issue) {
            if (isset($core[$id])) {
                $failedCore[$id] = $issue->code->value;
            }
        }
        if ($failedCore !== []) {
            $this->fail($failedCore);
        }

        return new Resolution($this->order($nodes, $excluded, $core), $excluded);
    }

    /**
     * @param array<string, string> $issues
     */
    private function fail(array $issues): never
    {
        throw new ModuleResolutionFailed(ModuleErrorCode::CoreUnresolvable, $issues);
    }

    /**
     * First direct problem of a module, checking requirements in ID order.
     * The detail lists every requirement that has that same problem.
     *
     * @param array<string, Manifest> $nodes loadable candidates
     * @param array<string, list<Manifest>> $byId
     * @param array<string, true> $off
     * @param array<string, true> $core
     */
    private function directIssue(Manifest $manifest, array $nodes, array $byId, array $off, array $core, string $kernelVersion): ?ResolutionIssue
    {
        $isCore = isset($core[$manifest->id->value]);
        /** @var array<string, list<string>> $found */
        $found = [];
        foreach ($manifest->requires as $dep => $constraint) {
            if ($dep === self::KERNEL_ID) {
                if (!Semver::satisfies($kernelVersion, $constraint)) {
                    $found[ResolutionCode::Incompatible->value][] = $dep;
                }
                continue;
            }
            if ($isCore && !isset($core[$dep])) {
                $found[ResolutionCode::CoreDependsOnNonCore->value][] = $dep;
            } elseif (isset($off[$dep])) {
                $found[ResolutionCode::DependencyUnavailable->value][] = $dep;
            } elseif (!isset($byId[$dep])) {
                $found[ResolutionCode::MissingDependency->value][] = $dep;
            } elseif (isset($nodes[$dep]) && !Semver::satisfies($nodes[$dep]->version, $constraint)) {
                $found[ResolutionCode::Incompatible->value][] = $dep;
            }
            // A duplicated dependency is handled by propagate().
        }
        // Fixed priority, so the reported code does not depend on iteration order.
        foreach (ResolutionCode::cases() as $code) {
            if (isset($found[$code->value])) {
                $detail = $found[$code->value];
                sort($detail, SORT_STRING);

                return new ResolutionIssue($code, $detail);
            }
        }

        return null;
    }

    /**
     * Marks every module that requires an excluded module, until nothing changes.
     *
     * @param array<string, Manifest> $nodes
     * @param array<string, ResolutionIssue> $excluded
     */
    private function propagate(array $nodes, array &$excluded): void
    {
        do {
            $changed = false;
            foreach ($nodes as $id => $manifest) {
                if (isset($excluded[$id])) {
                    continue;
                }
                $bad = [];
                foreach (array_keys($manifest->requires) as $dep) {
                    if (isset($excluded[$dep])) {
                        $bad[] = $dep;
                    }
                }
                if ($bad !== []) {
                    sort($bad, SORT_STRING);
                    $excluded[$id] = new ResolutionIssue(ResolutionCode::DependencyExcluded, $bad);
                    $changed = true;
                }
            }
        } while ($changed);
    }

    /**
     * Excludes cycle members, then their dependents. A cycle member is a
     * remaining module that can reach itself through remaining modules.
     *
     * @param array<string, Manifest> $nodes
     * @param array<string, ResolutionIssue> $excluded
     */
    private function markCycles(array $nodes, array &$excluded): void
    {
        $remaining = array_diff_key($nodes, $excluded);
        $edges = [];
        foreach ($remaining as $id => $manifest) {
            $edges[$id] = array_values(array_filter(
                array_keys($manifest->requires),
                static fn(string $dep): bool => isset($remaining[$dep]),
            ));
        }

        // Kahn: what cannot be peeled off is a cycle or depends on one.
        $left = $edges;
        do {
            $peeled = false;
            foreach ($left as $id => $deps) {
                if (array_diff($deps, array_diff(array_keys($edges), array_keys($left))) === []) {
                    unset($left[$id]);
                    $peeled = true;
                }
            }
        } while ($peeled);
        if ($left === []) {
            return;
        }

        $reach = [];
        foreach (array_keys($left) as $id) {
            $reach[$id] = $this->reachable($id, $left);
        }
        $cycles = [];
        foreach (array_keys($left) as $id) {
            if (in_array($id, $reach[$id], true)) {
                // The cycle of $id: nodes reachable from it that also reach it.
                $members = [$id];
                foreach ($reach[$id] as $other) {
                    if (in_array($id, $reach[$other] ?? [], true)) {
                        $members[] = $other;
                    }
                }
                $members = array_values(array_unique($members));
                sort($members, SORT_STRING);
                $cycles[$id] = $members;
            }
        }
        foreach ($cycles as $id => $members) {
            $excluded[$id] = new ResolutionIssue(ResolutionCode::DependencyCycle, $members);
        }
        $this->propagate($nodes, $excluded);
    }

    /**
     * @param array<string, list<string>> $edges
     *
     * @return list<string>
     */
    private function reachable(string $from, array $edges): array
    {
        $seen = [];
        $stack = $edges[$from] ?? [];
        while ($stack !== []) {
            $id = array_pop($stack);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            foreach ($edges[$id] ?? [] as $next) {
                $stack[] = $next;
            }
        }

        return array_keys($seen);
    }

    /**
     * Kahn ordering. Ready nodes are picked core first, then by ID ascending.
     *
     * @param array<string, Manifest> $nodes
     * @param array<string, ResolutionIssue> $excluded
     * @param array<string, true> $core
     *
     * @return list<string>
     */
    private function order(array $nodes, array $excluded, array $core): array
    {
        $pending = [];
        foreach (array_diff_key($nodes, $excluded) as $id => $manifest) {
            $pending[$id] = array_values(array_filter(
                array_keys($manifest->requires),
                static fn(string $dep): bool => $dep !== self::KERNEL_ID,
            ));
        }

        $order = [];
        $done = [];
        while ($pending !== []) {
            $ready = [];
            foreach ($pending as $id => $deps) {
                if (array_diff($deps, array_keys($done)) === []) {
                    $ready[] = $id;
                }
            }
            if ($ready === []) {
                // Unreachable: cycles were excluded. Fail loudly instead of looping.
                throw new \LogicException('Dependency ordering found no ready module.');
            }
            usort($ready, static fn(string $a, string $b): int => [isset($core[$a]) ? 0 : 1, $a] <=> [isset($core[$b]) ? 0 : 1, $b]);
            $next = $ready[0];
            $order[] = $next;
            $done[$next] = true;
            unset($pending[$next]);
        }

        return $order;
    }
}
