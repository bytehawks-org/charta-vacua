<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Lifecycle;

/**
 * Port for persisted component states (ADR-020 section 7).
 *
 * The M0 adapter is a JSON file. A database adapter replaces it later without
 * changing this port. Implementations fail closed: unreadable or malformed
 * data raises {@see StateException}; it is never treated as "no states".
 */
interface ComponentStateStore
{
    /**
     * @return array<string, ComponentRecord> component ID => record
     *
     * @throws StateException when the stored data is corrupt or unreadable
     */
    public function all(): array;

    /**
     * @throws StateException when the stored data is corrupt or unreadable
     */
    public function get(string $id): ?ComponentRecord;

    /**
     * Persists one record, replacing the previous record of the same ID.
     *
     * @throws StateException when the stored data is corrupt or cannot be written
     */
    public function save(ComponentRecord $record): void;

    /**
     * Persists one record only when the stored state still equals the expected one.
     *
     * The comparison and the write are one atomic step. It protects an
     * administrative change that was validated against a state read earlier.
     *
     * @param ComponentState|null $expected state read before; null means the component has no record yet
     *
     * @throws StateException `kernel.state.conflict` when the stored state differs,
     *                        or when the stored data is corrupt or cannot be written
     */
    public function compareAndSave(ComponentRecord $record, ?ComponentState $expected): void;
}
