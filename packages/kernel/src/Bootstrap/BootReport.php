<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Bootstrap;

/**
 * Per-component result of one kernel boot, in load order followed by the rest.
 */
final readonly class BootReport
{
    /**
     * @param array<string, ComponentReport> $components component ID => report
     */
    public function __construct(public array $components) {}

    public function get(string $id): ?ComponentReport
    {
        return $this->components[$id] ?? null;
    }

    /**
     * @return list<string> IDs with the given outcome
     */
    public function idsWith(ComponentOutcome $outcome): array
    {
        $ids = [];
        foreach ($this->components as $id => $report) {
            if ($report->outcome === $outcome) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
