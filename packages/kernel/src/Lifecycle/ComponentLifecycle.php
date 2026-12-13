<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Lifecycle;

use ChartaVacua\Kernel\Clock\Clock;
use ChartaVacua\Kernel\Error\ErrorCode;

/**
 * Administrative lifecycle operations (used by the CLI in a later task, by the
 * kernel boot and by tests). Each operation validates the transition against
 * {@see TransitionPolicy} and writes the store.
 *
 * Core components are always active and not state-managed: every operation on a
 * core ID is refused with `kernel.lifecycle.core_immutable`.
 *
 * M0 limits: `install()` only changes the state. There are no migrations and no
 * install hook yet (they arrive with M1 and M5). The write is a compare-and-set
 * against the state read for the check: when another process changed the
 * component in between, the operation fails with `kernel.state.conflict`.
 */
final class ComponentLifecycle
{
    /** @var array<string, true> */
    private readonly array $coreIds;

    /**
     * @param list<string> $coreIds IDs of core modules, from the composition root
     */
    public function __construct(
        private readonly ComponentStateStore $store,
        private readonly Clock $clock,
        array $coreIds,
    ) {
        $this->coreIds = array_fill_keys($coreIds, true);
    }

    /** Creates the record of a new component (`[*] -> Discovered`). */
    public function discover(string $id): void
    {
        $this->transition($id, ComponentState::Discovered);
    }

    public function validate(string $id): void
    {
        $this->transition($id, ComponentState::Validated);
    }

    public function reject(string $id, ErrorCode $reason): void
    {
        $this->transition($id, ComponentState::Rejected, $reason);
    }

    /** Validated or Uninstalled to Installed. State change only in M0. */
    public function install(string $id): void
    {
        $this->transition($id, ComponentState::Installed);
    }

    /** Installed, Disabled, Incompatible (compatible now) or Failed (retry) to Enabled. */
    public function enable(string $id): void
    {
        $this->transition($id, ComponentState::Enabled);
    }

    public function disable(string $id): void
    {
        $this->transition($id, ComponentState::Disabled);
    }

    public function uninstall(string $id): void
    {
        $this->transition($id, ComponentState::Uninstalled);
    }

    public function markFailed(string $id, ErrorCode $reason): void
    {
        $this->transition($id, ComponentState::Failed, $reason);
    }

    public function markIncompatible(string $id, ErrorCode $reason): void
    {
        $this->transition($id, ComponentState::Incompatible, $reason);
    }

    /**
     * True when the transition is allowed now. Core IDs always return false.
     */
    public function canTransition(string $id, ComponentState $to): bool
    {
        if (isset($this->coreIds[$id])) {
            return false;
        }

        return TransitionPolicy::allows($this->store->get($id)?->state, $to);
    }

    /**
     * @throws LifecycleException for a core ID, an unknown component or a forbidden transition
     * @throws StateException when the store is corrupt or not writable, or `kernel.state.conflict`
     *                        when the component changed after the state was read
     */
    public function transition(string $id, ComponentState $to, ?ErrorCode $reason = null): void
    {
        if (isset($this->coreIds[$id])) {
            throw new LifecycleException(LifecycleErrorCode::CoreImmutable, 'Core components are always active and cannot change state.', ['component' => $id]);
        }
        $from = $this->store->get($id)?->state;
        if ($from === null && $to !== ComponentState::Discovered) {
            throw new LifecycleException(LifecycleErrorCode::UnknownComponent, 'Component has no state record.', ['component' => $id]);
        }
        if (!TransitionPolicy::allows($from, $to)) {
            throw new LifecycleException(
                LifecycleErrorCode::InvalidTransition,
                sprintf('Transition %s -> %s is not allowed.', $from === null ? 'none' : $from->value, $to->value),
                ['component' => $id, 'from' => $from?->value, 'to' => $to->value],
            );
        }
        $this->store->compareAndSave(
            new ComponentRecord($id, $to, $reason === null ? null : (string) $reason->value, $this->clock->now()),
            $from,
        );
    }
}
