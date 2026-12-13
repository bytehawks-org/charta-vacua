<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Bootstrap;

use ChartaVacua\Kernel\Lifecycle\ComponentLifecycle;
use ChartaVacua\Kernel\Lifecycle\ComponentState;
use ChartaVacua\Kernel\Lifecycle\LifecycleErrorCode;

/**
 * Runs register and boot of one non-core component under fault isolation
 * (ADR-020 section 6).
 *
 * - A boot marker is written before the work and deleted afterwards (also when
 *   the work throws). A crash that skips shutdown functions leaves it behind.
 * - A shutdown function, installed once per process, handles uncatchable fatal
 *   errors (memory exhaustion, time limit, compile errors): if one occurred
 *   while a component was current, the component is saved as Failed with
 *   `kernel.lifecycle.fatal_error` and its marker is removed. A reserve of
 *   about 256 KiB is released first so the handler has memory to work with.
 * - Throwables of the work are returned to the kernel, which decides what they mean.
 *
 * The "current component" is process-global state on purpose: PHP shutdown
 * functions cannot receive arguments from the failing code. It is set only
 * while `run()` executes. Nested runs are refused.
 *
 * Limit: `exit()` inside a module is not a fatal error; it leaves the marker,
 * and the component is quarantined after the marker TTL.
 */
final class FaultGuard
{
    private const int FATAL = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR;
    private const int RESERVE_BYTES = 262_144;

    private static bool $installed = false;
    private static ?string $reserve = null;
    private static ?self $active = null;

    private ?string $currentId = null;
    private ?string $currentMarker = null;

    public function __construct(
        private readonly ComponentLifecycle $lifecycle,
        private readonly BootMarkers $markers,
    ) {}

    /**
     * Runs the work and returns the Throwable it threw, or null on success.
     *
     * Returning the Throwable (instead of rethrowing) keeps two failures apart:
     * a module fault is returned, while a failure of the guard itself (marker
     * directory not writable) propagates as an exception. The kernel fails
     * closed on the latter; it never mistakes it for a module fault.
     *
     * @throws \LogicException on a nested run
     * @throws \ChartaVacua\Kernel\Lifecycle\StateException when the marker cannot be written
     */
    public function run(string $componentId, BootPhase $phase, \Closure $work): ?\Throwable
    {
        if (self::$active !== null) {
            throw new \LogicException('Fault guard runs cannot be nested.');
        }
        self::install();
        $marker = $this->markers->create($componentId, $phase);
        $this->currentId = $componentId;
        $this->currentMarker = $marker;
        self::$active = $this;
        try {
            $work();

            return null;
        } catch (\Throwable $e) {
            return $e;
        } finally {
            self::$active = null;
            $this->currentId = null;
            $this->currentMarker = null;
            $this->markers->delete($marker);
        }
    }

    private static function install(): void
    {
        if (self::$installed) {
            return;
        }
        self::$installed = true;
        self::$reserve ??= str_repeat('x', self::RESERVE_BYTES);
        register_shutdown_function(self::onShutdown(...));
    }

    /**
     * @internal registered with `register_shutdown_function`; public so PHP can call it
     */
    public static function onShutdown(): void
    {
        self::$reserve = null;
        $guard = self::$active;
        if ($guard === null || $guard->currentId === null) {
            return;
        }
        $error = error_get_last();
        if ($error === null || ($error['type'] & self::FATAL) === 0) {
            return;
        }
        try {
            if ($guard->lifecycle->canTransition($guard->currentId, ComponentState::Failed)) {
                $guard->lifecycle->markFailed($guard->currentId, LifecycleErrorCode::FatalError);
            }
            if ($guard->currentMarker !== null) {
                $guard->markers->delete($guard->currentMarker);
            }
        } catch (\Throwable) {
            // Nothing can be reported from a shutdown function. The marker is
            // kept, so the stale-marker recovery quarantines the component later.
        }
    }
}
