<?php

declare(strict_types=1);

// Composition root entry (ADR-022). Returns a factory: (project root, environment) -> Application.
// Entrypoints (public/index.php, bin/charta) call it; tests call it with a temporary root.

use ChartaVacua\Core\Application;

require_once dirname(__DIR__) . '/vendor/autoload.php';

return static fn(string $projectRoot, array $env): Application => new Application($projectRoot, $env);
