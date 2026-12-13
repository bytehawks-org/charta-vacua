<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Bootstrap;

use ChartaVacua\Kernel\Lifecycle\ComponentState;

/**
 * Boot result of one component. Holds codes only, never exception messages.
 */
final readonly class ComponentReport
{
    /**
     * @param string $id module ID, or `manifest#<n>` for a manifest whose ID is unreadable
     * @param string|null $code stable error code value that explains the outcome
     * @param ComponentState|null $state persisted state after the boot; null for core and unknown components
     */
    public function __construct(
        public string $id,
        public bool $core,
        public ComponentOutcome $outcome,
        public ?string $code = null,
        public ?ComponentState $state = null,
    ) {}
}
