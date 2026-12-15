<?php

declare(strict_types=1);

namespace ChartaVacua\Core;

/**
 * Infrastructure part of `/readyz` (ADR-023 section 6): the check that the
 * instance can do its work beyond the kernel and the state store.
 *
 * The default implementation is {@see DatabaseReadiness}. The composition
 * root ({@see Application}) accepts another probe, so tests of the HTTP
 * behaviour run without a database. This is an internal seam, not an
 * extension point: modules cannot register probes.
 */
interface ReadinessProbe
{
    /**
     * @throws \RuntimeException when the instance is not ready; the cause must not leak to the response
     */
    public function assertReady(): void;
}
