<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Lifecycle;

/**
 * Implemented by long-lived services that keep per-request state.
 *
 * The container calls {@see reset()} on every instantiated singleton when the
 * request scope ends, so a worker process never leaks state between requests.
 */
interface ResetsState
{
    public function reset(): void;
}
