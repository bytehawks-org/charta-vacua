<?php

declare(strict_types=1);

namespace ChartaVacua\Core;

use ChartaVacua\Http\HttpSettings;
use ChartaVacua\Http\Route;
use ChartaVacua\Http\RouteCollector;
use ChartaVacua\Kernel\Container\Container;
use ChartaVacua\Kernel\Lifecycle\ComponentStateStore;
use ChartaVacua\Kernel\Module\ModuleContext;
use ChartaVacua\Kernel\Module\ModuleInterface;
use ChartaVacua\Kernel\Module\ModuleRegistration;
use ChartaVacua\Identity\Audit\AuditRecorder;
use ChartaVacua\Identity\Authz\Authorizer;
use ChartaVacua\Identity\Authz\PermissionDefinition;
use ChartaVacua\Identity\Authz\PermissionRegistry;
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
            $database = $c->get('core.readiness_probe');
            \assert($store instanceof ComponentStateStore && $responses instanceof ResponseFactoryInterface && $streams instanceof StreamFactoryInterface && $database instanceof ReadinessProbe);

            return new ReadyzHandler($store, $responses, $streams, $database);
        });
        $registration->contribute(RouteCollector::REGISTRY, 'core.readyz', new Route('GET', '/readyz', 'core.readyz', self::OWNER, 'core.http.readyz'));

        // API documentation (ADR-010 rev. 2, TM-14): permission `core.api_docs.read` (the ADR-026 segment rule: first segment = `core`).
        // Identity migration 0007 grants it to the built-in `admin` role; no other role gets it.
        $registration->contribute(PermissionRegistry::REGISTRY, ApiDocsHandler::PERMISSION, new PermissionDefinition(ApiDocsHandler::PERMISSION, self::OWNER, 'core.permission.label.api_docs_read'));
        foreach (ApiDocsResource::cases() as $resource) {
            $serviceId = 'core.http.' . $resource->operationId();
            $registration->singleton($serviceId, static function (Container $c) use ($resource): ApiDocsHandler {
                $settings = $c->get('core.http_settings');
                $authorizer = $c->get('identity.authorizer');
                $audit = $c->get('identity.audit_recorder');
                $document = $c->get('core.openapi_deployment_document');
                $responses = $c->get('core.response_factory');
                $streams = $c->get('core.stream_factory');
                \assert($settings instanceof HttpSettings && $authorizer instanceof Authorizer && $audit instanceof AuditRecorder);
                \assert($document instanceof \Closure && $responses instanceof ResponseFactoryInterface && $streams instanceof StreamFactoryInterface);

                return new ApiDocsHandler($resource, $settings->apiDocsPublic, $authorizer, $audit, static function () use ($document): string {
                    $text = $document();
                    \assert(is_string($text));

                    return $text;
                }, dirname(__DIR__) . '/assets', $responses, $streams);
            });
            $registration->contribute(RouteCollector::REGISTRY, $resource->operationId(), new Route('GET', $resource->path(), $resource->operationId(), self::OWNER, $serviceId));
        }
    }

    public function boot(ModuleContext $context): void {}
}
