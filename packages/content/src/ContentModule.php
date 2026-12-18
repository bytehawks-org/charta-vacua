<?php

declare(strict_types=1);

namespace ChartaVacua\Content;

use ChartaVacua\Content\Application\ContentAccess;
use ChartaVacua\Content\Application\ContentAudit;
use ChartaVacua\Content\Application\ContentPayloadValidator;
use ChartaVacua\Content\Application\ContentRequestParser;
use ChartaVacua\Content\Application\ContentUseCases;
use ChartaVacua\Content\Application\CreateContent;
use ChartaVacua\Content\Application\DeleteContent;
use ChartaVacua\Content\Application\GetContent;
use ChartaVacua\Content\Application\GetRevision;
use ChartaVacua\Content\Application\ListContents;
use ChartaVacua\Content\Application\ListContentTypes;
use ChartaVacua\Content\Application\ListRevisions;
use ChartaVacua\Content\Application\PreviewContent;
use ChartaVacua\Content\Application\PublishContent;
use ChartaVacua\Content\Application\UnpublishContent;
use ChartaVacua\Content\Application\ReviseContent;
use ChartaVacua\Content\Document\DocumentNormalizer;
use ChartaVacua\Content\Document\DocumentValidator;
use ChartaVacua\Content\Document\TypeRegistry;
use ChartaVacua\Content\Domain\Locale\FallbackResolver;
use ChartaVacua\Content\Domain\Locale\LocalePolicy;
use ChartaVacua\Content\Domain\Type\ContentTypeRegistry;
use ChartaVacua\Content\Infrastructure\Persistence\PgRepositoryFactory;
use ChartaVacua\Content\Infrastructure\Type\ContentTypeLoader;
use ChartaVacua\Content\Presentation\Http\ApiOperation;
use ChartaVacua\Content\Presentation\Http\ContentApi;
use ChartaVacua\Content\Presentation\Http\RequestSchemaValidator;
use ChartaVacua\Content\Presentation\Cli\ContentCreateCommand;
use ChartaVacua\Content\Presentation\Cli\ContentDeleteCommand;
use ChartaVacua\Content\Presentation\Cli\ContentListCommand;
use ChartaVacua\Content\Presentation\Cli\ContentPublishCommand;
use ChartaVacua\Content\Presentation\Cli\ContentUnpublishCommand;
use ChartaVacua\Content\Presentation\Cli\ContentReviseCommand;
use ChartaVacua\Content\Presentation\Cli\ContentShowCommand;
use ChartaVacua\Content\Presentation\Cli\ContentTypeListCommand;
use ChartaVacua\Database\Audit\AuditSourceRegistry;
use ChartaVacua\Database\Audit\TableAuditSource;
use ChartaVacua\Database\TransactionalConnection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Http\RequestContextHolder;
use ChartaVacua\Http\Route;
use ChartaVacua\Http\RouteCollector;
use ChartaVacua\Identity\Authz\Authorizer;
use ChartaVacua\Identity\Authz\PermissionDefinition;
use ChartaVacua\Identity\Authz\PermissionRegistry;
use ChartaVacua\Kernel\Clock\SystemClock;
use ChartaVacua\Kernel\Container\Container;
use ChartaVacua\Kernel\Module\ModuleContext;
use ChartaVacua\Kernel\Module\ModuleInterface;
use ChartaVacua\Kernel\Module\ModuleRegistration;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Entrypoint of `charta/content` (manifest `packages/content/module.json`).
 *
 * Core module (ADR-003, ADR-024 section 1): always active. It registers:
 *  - `content.type_registry`: the content types of `content-types/`, read on first use;
 *  - `content.locale_policy`: the locale policy built from the validated settings;
 *  - `content.fallback_resolver`: the fallback resolver;
 *  - the permissions of ADR-027 section 3 in the registry `auth.permissions`, `content.audit` and `content.access` (the authorization rules
 *    over `identity.authorizer`), and the audit source of `cv_content_audit` in `audit.sources` (ADR-026 sections 1 to 4);
 *  - `content.use_cases`: the use cases (ADR-024 section 1, ADR-027), on the connection `core.database_connection`;
 *  - `content.http.api`: the HTTP operations (ADR-024 section 6), with one handler service
 *    `content.http.<operation>` per route and the routes in the `http.routes` registry;
 *  - the `content:*` commands in the `cli.commands` registry (ADR-024 section 7, ADR-027 section 2); they run as the operator principal.
 *
 * The commands get their use cases lazily from the module context that the
 * kernel hands to {@see self::boot()}, so registering them opens no connection.
 *
 * The settings (`core.content_settings`), the connection, the PSR-17 factories and the
 * OpenAPI document provider (`core.openapi_document`, a `Closure` that returns the text assembled from the module fragments) are defined by the composition root.
 * Authentication of the API is a middleware of `charta/identity`, wired by the composition root, not part of this module.
 * Migrations are not registered here: the migrator reads
 * `migrations/pgsql/` of the module root (ADR-023).
 */
final class ContentModule implements ModuleInterface
{
    public const string OWNER = 'charta/content';

    /** Type ID prefix reserved for the core distribution (ADR-024 section 3). */
    public const string CORE_TYPE_PREFIX = 'core';

    /** Registry of CLI commands, defined by the composition root. */
    private const string CLI_REGISTRY = 'cli.commands';

    private ?ModuleContext $context = null;

    /** Permissions of this module (ADR-027 section 3): permission => label message key. */
    private const array PERMISSIONS = [
        ContentAccess::ITEM_READ => 'content.permission.label.item_read',
        ContentAccess::DRAFT_READ => 'content.permission.label.draft_read',
        ContentAccess::DRAFT_READ_OWN => 'content.permission.label.draft_read_own',
        ContentAccess::ITEM_CREATE => 'content.permission.label.item_create',
        ContentAccess::ITEM_UPDATE => 'content.permission.label.item_update',
        'content.item.update_own' => 'content.permission.label.item_update_own',
        ContentAccess::ITEM_DELETE => 'content.permission.label.item_delete',
        'content.item.delete_own' => 'content.permission.label.item_delete_own',
        ContentAccess::ITEM_PUBLISH => 'content.permission.label.item_publish',
    ];

    public function register(ModuleRegistration $registration): void
    {
        foreach (self::PERMISSIONS as $permission => $labelKey) {
            $registration->contribute(PermissionRegistry::REGISTRY, $permission, new PermissionDefinition($permission, self::OWNER, $labelKey));
        }
        // The read side of cv_content_audit. The connection is resolved at the first read, so registering opens none.
        $registration->contribute(AuditSourceRegistry::REGISTRY, 'content', new TableAuditSource(self::OWNER, ContentAudit::TABLE, function (): TransactionalConnection {
            $connection = ($this->context ?? throw new \LogicException('The content module is not booted.'))->service('core.database_connection');
            \assert($connection instanceof TransactionalConnection);

            return $connection;
        }));
        $registration->singleton('content.audit', static function (Container $c): ContentAudit {
            $connection = $c->get('core.database_connection');
            \assert($connection instanceof TransactionalConnection);

            // The correlation ID is looked up at each write: the request context belongs to the current request only.
            $correlation = static function () use ($c): ?string {
                $holder = $c->get('core.http.request_context');
                \assert($holder instanceof RequestContextHolder);

                return $holder->has() ? $holder->get()->correlationId : null;
            };

            return new ContentAudit(new TransactionManager($connection), new SystemClock(), $correlation);
        });
        $registration->singleton('content.access', static function (Container $c): ContentAccess {
            $authorizer = $c->get('identity.authorizer');
            $audit = $c->get('content.audit');
            \assert($authorizer instanceof Authorizer && $audit instanceof ContentAudit);

            return new ContentAccess($authorizer, $audit);
        });
        $registration->singleton('content.type_registry', static function (): ContentTypeRegistry {
            $loader = new ContentTypeLoader(TypeRegistry::core(), self::OWNER, self::CORE_TYPE_PREFIX);

            return $loader->loadDirectory(dirname(__DIR__) . '/content-types');
        });
        $registration->singleton('content.locale_policy', static function (Container $c): LocalePolicy {
            $settings = $c->get('core.content_settings');
            \assert($settings instanceof ContentSettings);

            return $settings->policy;
        });
        $registration->singleton('content.fallback_resolver', static function (Container $c): FallbackResolver {
            $policy = $c->get('content.locale_policy');
            \assert($policy instanceof LocalePolicy);

            return new FallbackResolver($policy);
        });
        $registration->singleton('content.use_cases', static function (Container $c): ContentUseCases {
            $connection = $c->get('core.database_connection');
            $types = $c->get('content.type_registry');
            $policy = $c->get('content.locale_policy');
            $access = $c->get('content.access');
            $audit = $c->get('content.audit');
            \assert($connection instanceof TransactionalConnection && $types instanceof ContentTypeRegistry && $policy instanceof LocalePolicy);
            \assert($access instanceof ContentAccess && $audit instanceof ContentAudit);

            $documents = TypeRegistry::core();
            $validator = new ContentPayloadValidator(new DocumentValidator($documents), new DocumentNormalizer($documents), $documents);
            $transactions = new TransactionManager($connection);
            $repositories = new PgRepositoryFactory();

            return new ContentUseCases(
                new ContentRequestParser(),
                new ListContentTypes($types, $access),
                new CreateContent($transactions, $repositories, $types, $policy, $validator, $access, $audit),
                new ReviseContent($transactions, $repositories, $types, $validator, $access, $audit),
                new GetContent($transactions, $repositories, $access),
                new ListContents($transactions, $repositories, $access),
                new ListRevisions($transactions, $repositories, $access),
                new GetRevision($transactions, $repositories, $access),
                new DeleteContent($transactions, $repositories, $access, $audit),
                new PublishContent($transactions, $repositories, $access, $audit),
                new UnpublishContent($transactions, $repositories, $access, $audit),
                new PreviewContent($transactions, $repositories, $access),
                $access,
            );
        });

        $registration->singleton('content.http.api', static function (Container $c): ContentApi {
            $useCases = $c->get('content.use_cases');
            $document = $c->get('core.openapi_document');
            $responses = $c->get('core.response_factory');
            $streams = $c->get('core.stream_factory');
            \assert($useCases instanceof ContentUseCases && $document instanceof \Closure && $responses instanceof ResponseFactoryInterface && $streams instanceof StreamFactoryInterface);

            return new ContentApi($useCases, new RequestSchemaValidator($document), $responses, $streams);
        });
        // operationId => [method, path, operation of ContentApi]; the fragment `openapi/content.json` documents the same set.
        foreach ([
            'content.type.list' => ['GET', '/api/v1/content-types', static fn(ContentApi $api): \Closure => $api->listTypes(...)],
            'content.list' => ['GET', '/api/v1/contents', static fn(ContentApi $api): \Closure => $api->list(...)],
            'content.create' => ['POST', '/api/v1/contents', static fn(ContentApi $api): \Closure => $api->create(...)],
            'content.get' => ['GET', '/api/v1/contents/{id}', static fn(ContentApi $api): \Closure => $api->get(...)],
            'content.delete' => ['DELETE', '/api/v1/contents/{id}', static fn(ContentApi $api): \Closure => $api->delete(...)],
            'content.revision.list' => ['GET', '/api/v1/contents/{id}/revisions', static fn(ContentApi $api): \Closure => $api->listRevisions(...)],
            'content.revision.create' => ['POST', '/api/v1/contents/{id}/revisions', static fn(ContentApi $api): \Closure => $api->revise(...)],
            'content.revision.get' => ['GET', '/api/v1/contents/{id}/revisions/{number}', static fn(ContentApi $api): \Closure => $api->getRevision(...)],
            'content.publish' => ['POST', '/api/v1/contents/{id}/publish', static fn(ContentApi $api): \Closure => $api->publish(...)],
            'content.unpublish' => ['POST', '/api/v1/contents/{id}/unpublish', static fn(ContentApi $api): \Closure => $api->unpublish(...)],
            'content.preview' => ['GET', '/api/v1/contents/{id}/preview', static fn(ContentApi $api): \Closure => $api->preview(...)],
        ] as $operationId => [$method, $path, $operation]) {
            $serviceId = 'content.http.' . $operationId;
            $registration->singleton($serviceId, static function (Container $c) use ($operation): ApiOperation {
                $api = $c->get('content.http.api');
                \assert($api instanceof ContentApi);

                return new ApiOperation($operation($api));
            });
            $registration->contribute(RouteCollector::REGISTRY, $operationId, new Route($method, $path, $operationId, self::OWNER, $serviceId));
        }

        $useCases = function (): ContentUseCases {
            $service = ($this->context ?? throw new \LogicException('The content module is not booted.'))->service('content.use_cases');
            \assert($service instanceof ContentUseCases);

            return $service;
        };
        foreach ([
            'type_list' => new ContentTypeListCommand($useCases),
            'list' => new ContentListCommand($useCases),
            'show' => new ContentShowCommand($useCases),
            'create' => new ContentCreateCommand($useCases),
            'revise' => new ContentReviseCommand($useCases),
            'delete' => new ContentDeleteCommand($useCases),
            'publish' => new ContentPublishCommand($useCases),
            'unpublish' => new ContentUnpublishCommand($useCases),
        ] as $key => $command) {
            $registration->contribute(self::CLI_REGISTRY, 'content.' . $key, $command);
        }
    }

    public function boot(ModuleContext $context): void
    {
        $this->context = $context;
    }
}
