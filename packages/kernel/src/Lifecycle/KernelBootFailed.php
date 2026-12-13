<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Lifecycle;

use ChartaVacua\Kernel\Error\KernelException;

/**
 * A core component failed: the kernel serves no partial application.
 *
 * The message names the component and the phase only. The original Throwable
 * is kept as `previous` for diagnostics; entrypoints must answer 503 without
 * details (ADR-020 section 6).
 */
final class KernelBootFailed extends KernelException
{
    /**
     * @param string $phase `manifest`, `resolve`, `register` or `boot`
     */
    public function __construct(
        public readonly string $componentId,
        public readonly string $phase,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            LifecycleErrorCode::CoreFailed,
            sprintf('Core component "%s" failed during %s.', $componentId, $phase),
            ['component' => $componentId, 'phase' => $phase],
            $previous,
        );
    }
}
