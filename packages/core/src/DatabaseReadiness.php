<?php

declare(strict_types=1);

namespace ChartaVacua\Core;

/**
 * Database part of `/readyz` (ADR-023 section 6, ADR-022).
 *
 * Not ready when the database is unreachable, misconfigured, or a core
 * migration is not applied. When the database is not required (see
 * {@see MigrationService::isRequired()}) the check passes without a connection.
 */
final class DatabaseReadiness implements ReadinessProbe
{
    public function __construct(private readonly MigrationService $migrations) {}

    /**
     * @throws \RuntimeException when the instance is not ready; the cause is not copied
     */
    public function assertReady(): void
    {
        if (!$this->migrations->isRequired()) {
            return;
        }
        try {
            $ready = $this->migrations->forReadiness()->isUpToDate();
        } catch (\Throwable) {
            throw new \RuntimeException('The database is not ready.');
        }
        if (!$ready) {
            throw new \RuntimeException('A core migration is pending.');
        }
    }
}
