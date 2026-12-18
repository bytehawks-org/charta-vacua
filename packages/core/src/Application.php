<?php

declare(strict_types=1);

namespace ChartaVacua\Core;

use ChartaVacua\Cli\Application as CliApplication;
use ChartaVacua\Cli\CliErrorCode;
use ChartaVacua\Cli\Command;
use ChartaVacua\Cli\Component\ComponentListCommand;
use ChartaVacua\Cli\Component\ComponentTransitionCommand;
use ChartaVacua\Cli\ExitCode;
use ChartaVacua\Cli\LocaleResolver;
use ChartaVacua\Cli\Output;
use ChartaVacua\Content\ContentModule;
use ChartaVacua\Content\ContentSettings;
use ChartaVacua\Database\Audit\AuditSourceRegistry;
use ChartaVacua\Database\Migration\MigrationModule;
use ChartaVacua\Database\PdoConnection;
use ChartaVacua\Http\BodyLimitMiddleware;
use ChartaVacua\Http\CorrelationIdMiddleware;
use ChartaVacua\Http\CorsMiddleware;
use ChartaVacua\Http\DispatchHandler;
use ChartaVacua\Http\ErrorMiddleware;
use ChartaVacua\Http\HttpSettings;
use ChartaVacua\Http\OriginPolicy;
use ChartaVacua\Http\LocaleMiddleware;
use ChartaVacua\Http\Pipeline;
use ChartaVacua\Http\RequestContextHolder;
use ChartaVacua\Http\RoutingMiddleware;
use ChartaVacua\Http\RouteCollector;
use ChartaVacua\Identity\Application\MfaEnrolmentPolicy;
use ChartaVacua\Identity\Auth\Authenticator;
use ChartaVacua\Identity\Auth\AuthenticationMiddleware;
use ChartaVacua\Identity\Authz\PermissionRegistry;
use ChartaVacua\Identity\IdentityModule;
use ChartaVacua\Identity\IdentitySettings;
use ChartaVacua\I18n\CatalogRepository;
use ChartaVacua\I18n\ErrorLogMessageReporter;
use ChartaVacua\I18n\LocaleTag;
use ChartaVacua\I18n\MessageFormatTranslator;
use ChartaVacua\I18n\RegistryCatalogSource;
use ChartaVacua\I18n\Translator;
use ChartaVacua\Kernel\Bootstrap\BootedKernel;
use ChartaVacua\Kernel\Bootstrap\ComponentOutcome;
use ChartaVacua\Kernel\Bootstrap\Kernel;
use ChartaVacua\Kernel\Clock\SystemClock;
use ChartaVacua\Kernel\Configuration\InvalidConfiguration;
use ChartaVacua\Kernel\Container\ContainerBuilder;
use ChartaVacua\Kernel\Error\ErrorCode;
use ChartaVacua\Kernel\Error\KernelException;
use ChartaVacua\Kernel\Lifecycle\ComponentLifecycle;
use ChartaVacua\Kernel\Lifecycle\JsonFileComponentStateStore;
use ChartaVacua\Kernel\Lifecycle\KernelBootFailed;
use ChartaVacua\Kernel\Lifecycle\LifecycleErrorCode;
use ChartaVacua\Kernel\Module\InvalidManifest;
use ChartaVacua\Kernel\Module\ManifestDiscovery;
use ChartaVacua\Kernel\Module\ManifestParser;
use ChartaVacua\Kernel\Registry\RegistrySet;
use ChartaVacua\OpenApi\DocumentGenerator;
use ChartaVacua\OpenApi\GenerateCommand;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Composition root (ADR-022 sections 1, 4, 6): the only place that wires
 * configuration, kernel, i18n, HTTP and CLI together.
 *
 * Nothing runs in the constructor. The kernel boots on the first call that
 * needs it, once per instance. `/healthz`, the recovery commands
 * (`component:*`) and the migration commands never boot the modules.
 *
 * Failure rules:
 *  - Invalid configuration: HTTP 503 with a fixed English problem body, CLI
 *    exit 78 with codes and key names only (never values).
 *  - Core failure or unusable state store: HTTP 503 with the same fixed body
 *    (no component ID); CLI commands other than the recovery ones exit 1 with
 *    `kernel.lifecycle.core_failed`. `list` and `help` fall back to the
 *    recovery commands.
 *  - Non-core failure: the application still serves; the component is
 *    reported Failed in the state store and in the log.
 *
 * Diagnostics go to the injected log sink (default `error_log()`), as one
 * line per event with codes and IDs only, never exception messages.
 */
final class Application
{
    private const string FIXED_503 = '{"status":503,"code":"kernel.unavailable"}';
    private const string FIXED_500 = '{"status":500,"code":"http.internal_error"}';
    private const string CLI_REGISTRY = 'cli.commands';
    /** Core modules: always active, never disabled (ADR-003). */
    /** Core module IDs: always active, allowed to use the reserved vendor `charta`. */
    public const array CORE_IDS = [CoreModule::OWNER, IdentityModule::OWNER, ContentModule::OWNER];
    private const array HELP_COMMANDS = ['list', 'help', '--help'];

    private ?Runtime $runtime = null;
    private ?\Throwable $bootError = null;
    private readonly \Closure $log;
    private readonly Psr17Factory $factory;

    /**
     * @param string $projectRoot absolute path of the project (config, extensions, var)
     * @param array<string, string> $env environment variables (never read from the process here)
     * @param \Closure|null $log `Closure(string): void` log sink; default `error_log()`
     * @param ReadinessProbe|null $readiness the infrastructure check of `/readyz`; default {@see DatabaseReadiness}.
     *                                       A seam for tests of the HTTP behaviour without a database.
     */
    public function __construct(
        private readonly string $projectRoot,
        private readonly array $env,
        ?\Closure $log = null,
        private readonly ?ReadinessProbe $readiness = null,
    ) {
        $this->log = $log ?? static function (string $line): void {
            error_log($line);
        };
        $this->factory = new Psr17Factory();
    }

    // ---------------------------------------------------------------- HTTP

    public function handleHttp(ServerRequestInterface $request): ResponseInterface
    {
        $method = $request->getMethod();
        if ($request->getUri()->getPath() === '/healthz' && ($method === 'GET' || $method === 'HEAD')) {
            return $this->json(200, '{"status":"ok"}', 'application/json');
        }

        try {
            $runtime = $this->runtime();
        } catch (\Throwable) {
            return $this->json(503, self::FIXED_503, 'application/problem+json');
        }

        try {
            return $this->pipeline($runtime)->handle($request);
        } catch (\Throwable $e) {
            // Middleware handles handler errors; this is a failure of the pipeline itself.
            $this->logUnhandled($e, '');

            return $this->json(500, self::FIXED_500, 'application/problem+json');
        } finally {
            $runtime->kernel->resetRequestScope();
        }
    }

    private function pipeline(Runtime $runtime): Pipeline
    {
        $container = $runtime->kernel->container();
        $holder = $container->get('core.http.request_context');
        \assert($holder instanceof RequestContextHolder);
        $settings = $runtime->settings;

        $authenticator = $container->get('identity.authenticator');
        $origins = $container->get('identity.origin_policy');
        $enrolment = $container->get('identity.mfa_enrolment_policy');
        \assert($authenticator instanceof Authenticator && $origins instanceof OriginPolicy && $enrolment instanceof MfaEnrolmentPolicy);

        return new Pipeline([
            new CorrelationIdMiddleware(),
            // CORS wraps the error middleware, so that a 401 or a 403 problem carries the CORS headers too.
            new CorsMiddleware($settings->http->corsAllowedOrigins, $this->factory),
            new LocaleMiddleware($settings->supportedLocales, $settings->defaultLocale, $holder),
            new ErrorMiddleware($runtime->translator, $settings->defaultLocale, $this->factory, $this->factory, $this->logUnhandled(...)),
            // Authentication, CSRF and the Origin check run before routing (ADR-025); they replace the M1 exposure guard.
            new AuthenticationMiddleware($authenticator, $origins, $holder, $enrolment, $settings->http->apiDocsPublic ? self::apiDocsOperations() : []),
            new BodyLimitMiddleware($settings->maxBodyBytes, $this->factory),
            new RoutingMiddleware($runtime->router),
        ], new DispatchHandler($container));
    }

    /**
     * The documentation operations that become anonymous when `http.api_docs.public` is true (literal `METHOD path`).
     *
     * @return list<string>
     */
    private static function apiDocsOperations(): array
    {
        return array_map(static fn(ApiDocsResource $r): string => 'GET ' . $r->path(), ApiDocsResource::cases());
    }

    private function json(int $status, string $body, string $type): ResponseInterface
    {
        return $this->factory->createResponse($status)
            ->withHeader('Content-Type', $type)
            ->withHeader('Cache-Control', 'no-store')
            ->withBody($this->factory->createStream($body));
    }

    private function logUnhandled(\Throwable $e, string $correlationId): void
    {
        $line = 'charta.http unhandled correlation=' . $correlationId . ' class=' . $e::class;
        if ($e instanceof KernelException) {
            $line .= ' code=' . $e->errorCode()->value;
        }
        ($this->log)($line);
    }

    // ----------------------------------------------------------------- CLI

    /**
     * @param list<string> $argv the arguments after the script name
     * @param resource $stdout
     * @param resource $stderr
     *
     * @return int exit code (0, 1, 2 or 78)
     */
    public function runCli(array $argv, $stdout, $stderr): int
    {
        $name = $argv[0] ?? 'list';
        if ($name === 'openapi:generate') {
            // Like /healthz and the configuration error path, it needs no configuration and boots no module (ADR-010, ADR-022).
            return $this->runOpenApiCli($argv, $stdout, $stderr);
        }
        try {
            $settings = SettingsLoader::load($this->projectRoot, $this->env);
        } catch (InvalidConfiguration $e) {
            return $this->configFailure($e, $stdout, $stderr);
        }
        $locale = LocaleResolver::resolve($this->env, $settings->defaultLocale);

        $needsDatabase = $name === 'migrate' || $name === 'migrate:status' || (str_starts_with($name, 'content:') && $name !== 'content:type:list') || str_starts_with($name, 'user:') || str_starts_with($name, 'role:') || str_starts_with($name, 'audit:') || str_starts_with($name, 'identity:');
        if ($needsDatabase && !in_array('--help', $argv, true)) {
            // These commands need a database. A missing host or name is a configuration error (exit 78), not a failure.
            try {
                $settings->database->assertConnectable();
            } catch (InvalidConfiguration $e) {
                return $this->configFailure($e, $stdout, $stderr);
            }
        }

        try {
            if (str_starts_with($name, 'component:') || $name === 'migrate' || $name === 'migrate:status') {
                return $this->recoveryApplication($settings)->run($argv, $this->output($stdout, $stderr, $this->coreTranslator($settings), $locale));
            }
            try {
                $runtime = $this->runtime();
            } catch (InvalidConfiguration $e) {
                return $this->configFailure($e, $stdout, $stderr);
            } catch (\Throwable $e) {
                if (in_array($name, self::HELP_COMMANDS, true)) {
                    return $this->recoveryApplication($settings)->run($argv, $this->output($stdout, $stderr, $this->coreTranslator($settings), $locale));
                }

                return $this->bootFailure($e, $this->output($stdout, $stderr, $this->coreTranslator($settings), $locale));
            }
            $recovery = [...$this->recoveryCommands($settings), $this->openApiCommand()];
            $commands = [...$recovery, ...$this->acceptedModuleCommands($recovery, $runtime->moduleCommands)];

            return (new CliApplication($commands))->run($argv, $this->output($stdout, $stderr, $runtime->translator, $locale));
        } catch (\Throwable $e) {
            $output = $this->output($stdout, $stderr, $this->coreTranslator($settings), $locale);
            $output->error($e instanceof KernelException ? $e->errorCode() : CliErrorCode::InternalError);

            return ExitCode::Failure->value;
        }
    }

    /**
     * Runs `openapi:generate` without configuration. The output locale comes
     * from the environment; the default is English.
     *
     * @param list<string> $argv
     * @param resource $stdout
     * @param resource $stderr
     */
    private function runOpenApiCli(array $argv, $stdout, $stderr): int
    {
        $en = LocaleTag::fromString('en');
        $translator = new MessageFormatTranslator(new CatalogRepository(new ArrayCatalogSource($this->coreCatalogDirectories())), $en);
        $output = $this->output($stdout, $stderr, $translator, LocaleResolver::resolve($this->env, $en));

        return (new CliApplication([$this->openApiCommand()]))->run($argv, $output);
    }

    private function openApiCommand(): GenerateCommand
    {
        return new GenerateCommand($this->openApiGenerator(), $this->projectRoot);
    }

    private function openApiGenerator(): DocumentGenerator
    {
        return new DocumentGenerator($this->corePackages(), self::CORE_IDS);
    }

    /**
     * @param resource $stdout
     * @param resource $stderr
     */
    private function output($stdout, $stderr, Translator $translator, LocaleTag $locale): Output
    {
        return new Output($stdout, $stderr, $translator, $locale);
    }

    private function bootFailure(\Throwable $e, Output $output): int
    {
        // The CLI is an administrative channel: show the stable code of the failure
        // (core failure, corrupt or unwritable state store). Never the message.
        $output->error($e instanceof KernelException ? $e->errorCode() : LifecycleErrorCode::CoreFailed);

        return ExitCode::Failure->value;
    }

    /**
     * Prints the code and the key names of a configuration error, never values.
     *
     * @param resource $stdout
     * @param resource $stderr
     */
    private function configFailure(InvalidConfiguration $e, $stdout, $stderr): int
    {
        $source = new ArrayCatalogSource($this->coreCatalogDirectories());
        $translator = new MessageFormatTranslator(new CatalogRepository($source), LocaleTag::fromString('en'));
        $output = new Output($stdout, $stderr, $translator, LocaleResolver::resolve($this->env, LocaleTag::fromString('en')));
        $output->error($e->errorCode());
        foreach ($e->violations as $violation) {
            fwrite($stderr, Output::sanitize('  ' . $violation->code->value . ' key=' . $violation->key . ' source=' . ($violation->source->value ?? 'none')) . "\n");
        }

        return ExitCode::Config->value;
    }

    private function migrationService(Settings $settings): MigrationService
    {
        return new MigrationService(
            $settings->database,
            $this->corePackages() . '/kernel',
            [
                new MigrationModule(IdentityModule::OWNER, $this->corePackages() . '/identity', [CoreModule::OWNER]),
                new MigrationModule(ContentModule::OWNER, $this->corePackages() . '/content', [CoreModule::OWNER, IdentityModule::OWNER]),
            ],
        );
    }

    private function recoveryApplication(Settings $settings): CliApplication
    {
        return new CliApplication($this->recoveryCommands($settings));
    }

    /**
     * Component commands. They run manifest-only discovery first, so a freshly
     * copied extension has a record before `component:install`. No module code runs.
     *
     * @return list<Command>
     */
    private function recoveryCommands(Settings $settings): array
    {
        $store = new JsonFileComponentStateStore($settings->stateDir);
        $clock = new SystemClock();
        $lifecycle = new ComponentLifecycle($store, $clock, self::CORE_IDS);
        $manifests = (new ManifestDiscovery($store, $lifecycle, $clock, self::CORE_IDS))->discover($this->extensionManifests());

        return [
            new ComponentListCommand($store, $manifests, self::CORE_IDS),
            ComponentTransitionCommand::install($lifecycle),
            ComponentTransitionCommand::enable($lifecycle),
            ComponentTransitionCommand::disable($lifecycle),
            new MigrateStatusCommand($this->migrationService($settings)),
            new MigrateCommand($this->migrationService($settings)),
        ];
    }

    /**
     * Keeps the module commands the CLI dispatcher accepts. A bad, reserved or
     * duplicate command is skipped and logged; it must not break the others.
     *
     * @param list<Command> $core commands that are always present
     * @param list<Command> $candidates
     *
     * @return list<Command>
     */
    private function acceptedModuleCommands(array $core, array $candidates): array
    {
        $accepted = $core;
        $result = [];
        foreach ($candidates as $command) {
            try {
                new CliApplication([...$accepted, $command]);
            } catch (\InvalidArgumentException) {
                ($this->log)('charta.cli command rejected');
                continue;
            }
            $accepted[] = $command;
            $result[] = $command;
        }

        return $result;
    }

    // ---------------------------------------------------------------- Boot

    /**
     * Boots once. A failure is kept and thrown again on later calls.
     *
     * @throws InvalidConfiguration
     * @throws \Throwable core failure or unusable state store
     */
    private function runtime(): Runtime
    {
        if ($this->bootError !== null) {
            throw $this->bootError;
        }

        try {
            return $this->runtime ??= $this->boot();
        } catch (\Throwable $e) {
            $this->bootError = $e;
            $this->logBootFailure($e);

            throw $e;
        }
    }

    private function boot(): Runtime
    {
        $settings = SettingsLoader::load($this->projectRoot, $this->env);

        $registries = new RegistrySet();
        RegistryCatalogSource::define($registries);
        RouteCollector::define($registries);
        $registries->define(self::CLI_REGISTRY);
        PermissionRegistry::define($registries);
        AuditSourceRegistry::define($registries);

        $store = new JsonFileComponentStateStore($settings->stateDir);
        $services = new ContainerBuilder();
        $owner = CoreModule::OWNER;
        $services->singleton($owner, 'core.state_store', static fn(): JsonFileComponentStateStore => $store);
        $services->singleton($owner, 'core.response_factory', fn(): Psr17Factory => $this->factory);
        $services->singleton($owner, 'core.stream_factory', fn(): Psr17Factory => $this->factory);
        $readiness = $this->readiness ?? new DatabaseReadiness($this->migrationService($settings));
        $services->singleton($owner, 'core.readiness_probe', static fn(): ReadinessProbe => $readiness);
        // The runtime connection of the core modules: lazy, so it opens only at the first statement.
        $services->singleton($owner, 'core.database_connection', static fn(): PdoConnection => new PdoConnection($settings->database));
        $identity = $settings->identity;
        $services->singleton($owner, 'core.identity_settings', static fn(): IdentitySettings => $identity);
        $http = $settings->http;
        $services->singleton($owner, 'core.http_settings', static fn(): HttpSettings => $http);
        $content = $settings->content;
        $services->singleton($owner, 'core.content_settings', static fn(): ContentSettings => $content);
        // The request body schemas come from the module fragments, which ship with the code (ADR-024 section 6). Nothing under docs/ is read.
        // The service is a provider: the validator calls it on the first validation and keeps the compiled schemas for the life of the process.
        $generator = $this->openApiGenerator();
        $provider = static fn(): string => $generator->assemble();
        $services->singleton($owner, 'core.openapi_document', static fn(): \Closure => $provider);
        $services->requestScoped($owner, 'core.http.request_context', static fn(): RequestContextHolder => new RequestContextHolder());

        // The active permissions (ADR-026 section 1). The registry is frozen after the kernel boot, so the service reads it on first use:
        // only permissions of active modules exist, and a rejected declaration is logged (code and key only), like a rejected route.
        $services->singleton($owner, 'core.permission_registry', function () use ($registries): PermissionRegistry {
            return PermissionRegistry::build($registries, function (string $key, string $reason): void {
                ($this->log)('charta.auth permission rejected key=' . preg_replace('/[^A-Za-z0-9._:\/-]/', '?', $key) . ' reason=' . $reason);
            });
        });

        // The audit sources of the active modules (ADR-026 section 4); read on first use, like the permission registry.
        $services->singleton($owner, 'core.audit_sources', function () use ($registries): AuditSourceRegistry {
            return AuditSourceRegistry::build($registries, function (string $key, string $reason): void {
                ($this->log)('charta.audit source rejected key=' . preg_replace('/[^A-Za-z0-9._:\/-]/', '?', $key) . ' reason=' . $reason);
            });
        });

        $paths = $this->extensionManifests();
        // The deployment document (ADR-010 rev. 2): core plus the fragments of ACTIVE extensions. The boot report exists only after
        // `$kernel->boot()`, so the closure reads it on first use; the text is built once per process. A rejected extension fragment
        // is logged with the sanitized component ID and the error code only, never a message or a path.
        /** @var \ArrayObject<int, BootedKernel> $bootHolder */
        $bootHolder = new \ArrayObject();
        /** @var \ArrayObject<int, string> $deployment */
        $deployment = new \ArrayObject();
        $services->singleton($owner, 'core.openapi_deployment_document', function () use ($bootHolder, $deployment, $generator, $paths): \Closure {
            return function () use ($bootHolder, $deployment, $generator, $paths): string {
                if (!isset($deployment[0])) {
                    $active = [];
                    foreach (isset($bootHolder[0]) ? $bootHolder[0]->report->components : [] as $id => $report) {
                        if ($report->outcome === ComponentOutcome::Loaded) {
                            $active[$id] = true;
                        }
                    }
                    $roots = array_intersect_key($this->moduleRoots($paths), $active);
                    $deployment[0] = $generator->deploymentDocument($roots, function (string $id, string $code): void {
                        ($this->log)('charta.openapi fragment rejected component=' . preg_replace('/[^A-Za-z0-9._:#\/-]/', '?', $id) . ' code=' . $code);
                    });
                }

                return $deployment[0];
            };
        });
        $kernel = new Kernel(
            [
                $owner => $this->corePackages() . '/kernel/module.json',
                IdentityModule::OWNER => $this->corePackages() . '/identity/module.json',
                ContentModule::OWNER => $this->corePackages() . '/content/module.json',
            ],
            $paths,
            $store,
            $settings->stateDir,
            $services,
            $registries,
            markerTtl: $settings->markerTtl,
        );
        $booted = $kernel->boot();
        $bootHolder[0] = $booted;

        $reporter = new ErrorLogMessageReporter($this->log);
        $catalogs = new RegistryCatalogSource($this->coreCatalogDirectories(), $registries, $this->moduleRoots($paths), $reporter);
        $translator = new MessageFormatTranslator(new CatalogRepository($catalogs), $settings->defaultLocale, $reporter);
        $router = RouteCollector::build($registries, function (string $key, ErrorCode $code): void {
            ($this->log)('charta.http route rejected key=' . preg_replace('/[^A-Za-z0-9._:\/-]/', '?', $key) . ' code=' . $code->value);
        });

        $commands = [];
        foreach ($registries->entries(self::CLI_REGISTRY) as $value) {
            if ($value instanceof Command) {
                $commands[] = $value;
            }
        }
        foreach ($booted->report->components as $report) {
            if ($report->outcome !== ComponentOutcome::Loaded && $report->outcome !== ComponentOutcome::Inactive) {
                ($this->log)('charta.kernel component=' . preg_replace('/[^A-Za-z0-9._:#\/-]/', '?', $report->id) . ' outcome=' . $report->outcome->value . ' code=' . ($report->code ?? '-'));
            }
        }

        return new Runtime($settings, $booted, $translator, $router, $commands);
    }



    private function logBootFailure(\Throwable $e): void
    {
        if ($e instanceof InvalidConfiguration) {
            $line = 'charta.kernel configuration invalid';
            foreach ($e->violations as $violation) {
                $line .= ' ' . $violation->code->value . ':' . preg_replace('/[^A-Za-z0-9._-]/', '?', $violation->key);
            }
        } elseif ($e instanceof KernelBootFailed) {
            $line = 'charta.kernel core failed component=' . $e->componentId . ' phase=' . $e->phase . ' cause=' . ($e->getPrevious() === null ? '-' : $e->getPrevious()::class);
        } else {
            $line = 'charta.kernel boot failed class=' . $e::class . ($e instanceof KernelException ? ' code=' . $e->errorCode()->value : '');
        }
        ($this->log)($line);
    }

    // ----------------------------------------------------------- Locations

    private function corePackages(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * @return array<string, string> core module ID => catalog directory
     */
    private function coreCatalogDirectories(): array
    {
        return [
            CoreModule::OWNER => $this->corePackages() . '/kernel/locales',
            IdentityModule::OWNER => $this->corePackages() . '/identity/locales',
            ContentModule::OWNER => $this->corePackages() . '/content/locales',
        ];
    }

    private function coreTranslator(Settings $settings): Translator
    {
        return new MessageFormatTranslator(
            new CatalogRepository(new ArrayCatalogSource($this->coreCatalogDirectories())),
            $settings->defaultLocale,
        );
    }

    /**
     * Non-core manifests: `extensions/<dir>/module.json`, one level, no code run.
     *
     * @return list<string>
     */
    private function extensionManifests(): array
    {
        $paths = glob($this->projectRoot . '/extensions/*/module.json', GLOB_NOSORT);
        $paths = $paths === false ? [] : array_values(array_filter($paths, is_file(...)));
        sort($paths);

        return $paths;
    }

    /**
     * @param list<string> $paths
     *
     * @return array<string, string> module ID => directory of its manifest (only manifests that parse)
     */
    private function moduleRoots(array $paths): array
    {
        $parser = new ManifestParser([]);
        $roots = [];
        foreach ($paths as $path) {
            try {
                $id = $parser->parseFile($path, $path)->id->value;
            } catch (InvalidManifest) {
                continue;
            }
            $roots[$id] ??= dirname($path);
        }

        return $roots;
    }
}
