<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

use ChartaVacua\Kernel\Registry\RegistrySet;

/**
 * Builds the {@see Router} from the frozen `http.routes` registry.
 *
 * A module contributes `contribute('http.routes', '<operationId>', Route)`. The
 * registry holds only entries of active modules, so routes of Disabled, Failed
 * or Incompatible modules never exist (K03). Contribution order is the boot
 * order, so a core route is registered first and wins every conflict.
 *
 * A bad contribution never breaks the application (GR-012): a value that is
 * not a {@see Route}, a route whose owner differs from the contributing module,
 * or a conflicting route is skipped and reported to `$onRejected` with the full
 * registry key (`<moduleId>:<operationId>`) and the code.
 */
final class RouteCollector
{
    public const string REGISTRY = 'http.routes';

    /** Defines the registry. Call it before the kernel registers modules. */
    public static function define(RegistrySet $registries): void
    {
        $registries->define(self::REGISTRY);
    }

    /**
     * @param \Closure(string, HttpErrorCode): void|null $onRejected receives the registry key and the reason
     */
    public static function build(RegistrySet $registries, ?\Closure $onRejected = null): Router
    {
        $builder = new RouterBuilder();
        foreach ($registries->entries(self::REGISTRY) as $fullKey => $value) {
            $owner = substr($fullKey, 0, (int) strpos($fullKey, ':'));
            if (!$value instanceof Route || $value->owner !== $owner) {
                $onRejected?->__invoke($fullKey, HttpErrorCode::RouteInvalid);
                continue;
            }
            try {
                $builder->add($value);
            } catch (HttpRouteException $e) {
                $onRejected?->__invoke($fullKey, $e->httpCode);
            }
        }

        return $builder->build();
    }
}
