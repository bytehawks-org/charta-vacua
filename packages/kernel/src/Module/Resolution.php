<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Module;

/**
 * Result of {@see DependencyResolver::resolve()}.
 */
final readonly class Resolution
{
    /**
     * @param list<string> $order IDs to load, dependencies first
     * @param array<string, ResolutionIssue> $excluded module ID => issue, sorted by ID
     */
    public function __construct(
        public array $order,
        public array $excluded,
    ) {}
}
