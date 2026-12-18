<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\OpenApi;

use ChartaVacua\Content\ContentModule;
use ChartaVacua\Database\Audit\AuditSourceRegistry;
use ChartaVacua\Identity\Authz\PermissionRegistry;
use ChartaVacua\Identity\IdentityModule;
use ChartaVacua\Core\CoreModule;
use ChartaVacua\Http\Route;
use ChartaVacua\Http\RouteCollector;
use ChartaVacua\Kernel\Bootstrap\Kernel;
use ChartaVacua\Kernel\Container\ContainerBuilder;
use ChartaVacua\Kernel\Lifecycle\JsonFileComponentStateStore;
use ChartaVacua\Kernel\Registry\RegistrySet;
use ChartaVacua\OpenApi\Fragment;
use ChartaVacua\OpenApi\FragmentLoader;
use Nyholm\Psr7\Factory\Psr17Factory;

/**
 * Route and operation sets for the route coverage check (ADR-010 rev. 2, check 3).
 *
 * Both sides are reduced to the strings `METHOD path operationId owner`.
 */
final class RouteSurface
{
    private const array HTTP_METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    /**
     * Routes in `http.routes` after a real kernel boot of the core modules (`charta/core`, `charta/identity`, `charta/content`) and the given extension manifests.
     *
     * @param list<string> $extensionManifests paths of non-core `module.json` files
     *
     * @return list<string> sorted
     */
    public static function routes(string $packagesDir, string $stateDir, array $extensionManifests = []): array
    {
        $registries = new RegistrySet();
        RouteCollector::define($registries);
        PermissionRegistry::define($registries);
        AuditSourceRegistry::define($registries);
        $registries->define('cli.commands'); // the fixture module also contributes a command, as in the composition root
        $store = new JsonFileComponentStateStore($stateDir);
        $factory = new Psr17Factory();
        $services = new ContainerBuilder();
        $services->singleton(CoreModule::OWNER, 'core.state_store', static fn(): JsonFileComponentStateStore => $store);
        $services->singleton(CoreModule::OWNER, 'core.response_factory', static fn(): Psr17Factory => $factory);
        $services->singleton(CoreModule::OWNER, 'core.stream_factory', static fn(): Psr17Factory => $factory);

        (new Kernel([CoreModule::OWNER => $packagesDir . '/kernel/module.json', IdentityModule::OWNER => $packagesDir . '/identity/module.json', ContentModule::OWNER => $packagesDir . '/content/module.json'], $extensionManifests, $store, $stateDir, $services, $registries))->boot();

        $routes = [];
        foreach ($registries->entries(RouteCollector::REGISTRY) as $route) {
            if ($route instanceof Route) {
                $routes[] = $route->method . ' ' . $route->pathTemplate . ' ' . $route->operationId . ' ' . $route->owner;
            }
        }
        sort($routes);

        return $routes;
    }

    /**
     * Documented operations without `x-charta-preboot`, read from the module fragments.
     *
     * @return list<string> sorted
     */
    public static function operations(string $packagesDir): array
    {
        $roots = [];
        $manifests = glob($packagesDir . '/*/module.json');
        foreach ($manifests === false ? [] : $manifests as $manifest) {
            $json = json_decode((string) file_get_contents($manifest), true, 16, JSON_THROW_ON_ERROR);
            if (is_array($json) && is_string($json['id'] ?? null)) {
                $roots[$json['id']] = dirname($manifest);
            }
        }
        $operations = [];
        foreach ((new FragmentLoader())->load($roots) as $fragment) {
            self::collect($fragment, $operations);
        }
        sort($operations);

        return $operations;
    }

    /**
     * @param list<string> $operations
     */
    private static function collect(Fragment $fragment, array &$operations): void
    {
        foreach ($fragment->paths as $path => $item) {
            foreach ($item as $key => $operation) {
                if (!in_array($key, self::HTTP_METHODS, true) || !is_array($operation) || ($operation['x-charta-preboot'] ?? false) === true) {
                    continue;
                }
                $operations[] = strtoupper($key) . ' ' . $path . ' ' . (is_string($operation['operationId'] ?? null) ? $operation['operationId'] : '') . ' ' . $fragment->owner;
            }
        }
    }
}
