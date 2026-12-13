<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Module;

use ChartaVacua\Kernel\Clock\Clock;
use ChartaVacua\Kernel\Lifecycle\ComponentLifecycle;
use ChartaVacua\Kernel\Lifecycle\ComponentRecord;
use ChartaVacua\Kernel\Lifecycle\ComponentState;
use ChartaVacua\Kernel\Lifecycle\ComponentStateStore;

/**
 * Manifest-only discovery for the recovery path (ADR-022 section 5).
 *
 * It parses manifest files and records the result in the state store, with the
 * same rules as steps 2 and 3 of {@see \ChartaVacua\Kernel\Bootstrap\Kernel::boot()}:
 * a new valid manifest becomes Discovered then Validated; a rejected one that
 * becomes valid again goes back to Validated; an unreadable manifest with a
 * readable ID becomes Rejected (Discovered) or Failed (Validated, Enabled).
 * It never loads an entrypoint class and never runs module code, so it is
 * safe when a module breaks the boot.
 *
 * The Kernel keeps its own inline copy of these rules to keep its report
 * unchanged; keep both in step.
 */
final class ManifestDiscovery
{
    /**
     * @param list<string> $coreIds IDs of core modules; a non-core manifest never changes their state
     */
    public function __construct(
        private readonly ComponentStateStore $store,
        private readonly ComponentLifecycle $lifecycle,
        private readonly Clock $clock,
        private readonly array $coreIds,
    ) {}

    /**
     * @param list<string> $paths paths of non-core `module.json` files
     *
     * @return list<Manifest> manifests that parsed and do not claim a core ID
     *
     * @throws \ChartaVacua\Kernel\Lifecycle\StateException when the state store is unusable
     */
    public function discover(array $paths): array
    {
        $parser = new ManifestParser([]);
        $valid = [];
        foreach ($paths as $path) {
            try {
                $manifest = $parser->parseFile($path, $path);
            } catch (InvalidManifest $e) {
                $this->reject($e);
                continue;
            }
            $id = $manifest->id->value;
            if (in_array($id, $this->coreIds, true)) {
                continue;
            }
            $state = $this->store->get($id)?->state;
            if ($state === null) {
                $this->lifecycle->discover($id);
                $state = ComponentState::Discovered;
            }
            if ($state === ComponentState::Rejected) {
                $this->lifecycle->transition($id, ComponentState::Discovered);
                $state = ComponentState::Discovered;
            }
            if ($state === ComponentState::Discovered) {
                $this->lifecycle->validate($id);
            }
            $valid[] = $manifest;
        }

        return $valid;
    }

    private function reject(InvalidManifest $e): void
    {
        $id = $e->moduleId;
        if ($id === null || in_array($id, $this->coreIds, true)) {
            return;
        }
        $code = $e->errorCode();
        $record = $this->store->get($id);
        if ($record === null) {
            $this->lifecycle->discover($id);
            $record = new ComponentRecord($id, ComponentState::Discovered, null, $this->clock->now());
        }
        if ($record->state === ComponentState::Discovered && $this->lifecycle->canTransition($id, ComponentState::Rejected)) {
            $this->lifecycle->reject($id, $code);
        } elseif ($record->state !== ComponentState::Rejected && $this->lifecycle->canTransition($id, ComponentState::Failed)) {
            $this->lifecycle->markFailed($id, $code);
        }
    }
}
