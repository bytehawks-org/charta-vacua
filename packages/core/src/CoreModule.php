<?php

declare(strict_types=1);

namespace ChartaVacua\Core;

use ChartaVacua\Http\Route;
use ChartaVacua\Http\RouteCollector;
use ChartaVacua\Kernel\Container\Container;
use ChartaVacua\Kernel\Lifecycle\ComponentStateStore;
use ChartaVacua\Kernel\Module\ModuleContext;
use ChartaVacua\Kernel\Module\ModuleInterface;
use ChartaVacua\Kernel\Module\ModuleRegistration;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Entrypoint of `charta/core` (manifest `packages/kernel/module.json`).
 *
 * It contributes the core HTTP routes. The kernel services it needs
 * (`core.state_store`, `core.response_factory`, `core.stream_factory`, `core.database_readiness`) are
 * defined by {@see Application} in the container builder before the boot.
 * `/healthz` is not a route: the application answers it before any boot.
 *
 * It lives in `packages/core` and not in `packages/kernel`, because it depends
 * on the HTTP package, which the kernel must not import.
 */
final class CoreModule implements ModuleInterface
{
    public const string OWNER = 'charta/core';

    public function register(ModuleRegistration $registration): void
    {
        $registration->singleton('core.http.readyz', static function (Container $c): ReadyzHandler {
            $store = $c->get('core.state_store');
            $responses = $c->get('core.response_factory');
            $streams = $c->get('core.stream_factory');
            $database = $c->get('core.database_readiness');
            \assert($store instanceof ComponentStateStore && $responses instanceof ResponseFactoryInterface && $streams instanceof StreamFactoryInterface && $database instanceof DatabaseReadiness);

            return new ReadyzHandler($store, $responses, $streams, $database);
        });
        $registration->contribute(RouteCollector::REGISTRY, 'core.readyz', new Route('GET', '/readyz', 'core.readyz', self::OWNER, 'core.http.readyz'));
    }

    public function boot(ModuleContext $context): void {}
}
