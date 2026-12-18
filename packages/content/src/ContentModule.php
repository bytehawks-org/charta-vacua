<?php

declare(strict_types=1);

namespace ChartaVacua\Content;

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
use ChartaVacua\Content\Presentation\Cli\ContentReviseCommand;
use ChartaVacua\Content\Presentation\Cli\ContentShowCommand;
use ChartaVacua\Content\Presentation\Cli\ContentTypeListCommand;
use ChartaVacua\Database\TransactionalConnection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Http\Route;
use ChartaVacua\Http\RouteCollector;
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
 *  - `content.use_cases`: the use cases (ADR-024 section 1), on the connection `core.database_connection`;
 *  - `content.http.api`: the HTTP operations (ADR-024 section 6), with one handler service
 *    `content.http.<operation>` per route and the routes in the `http.routes` registry;
 *  - the `content:*` commands in the `cli.commands` registry (ADR-024 section 7).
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

    public function register(ModuleRegistration $registration): void
    {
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
            \assert($connection instanceof TransactionalConnection && $types instanceof ContentTypeRegistry && $policy instanceof LocalePolicy);

            $documents = TypeRegistry::core();
            $validator = new ContentPayloadValidator(new DocumentValidator($documents), new DocumentNormalizer($documents), $documents);
            $transactions = new TransactionManager($connection);
            $repositories = new PgRepositoryFactory();

            return new ContentUseCases(
                new ContentRequestParser(),
                new ListContentTypes($types),
                new CreateContent($transactions, $repositories, $types, $policy, $validator),
                new ReviseContent($transactions, $repositories, $types, $validator),
                new GetContent($transactions, $repositories),
                new ListContents($transactions, $repositories),
                new ListRevisions($transactions, $repositories),
                new GetRevision($transactions, $repositories),
                new DeleteContent($transactions, $repositories),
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
        ] as $key => $command) {
            $registration->contribute(self::CLI_REGISTRY, 'content.' . $key, $command);
        }
    }

    public function boot(ModuleContext $context): void
    {
        $this->context = $context;
    }
}
