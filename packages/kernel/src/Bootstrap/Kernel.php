<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Bootstrap;

use ChartaVacua\Kernel\Clock\Clock;
use ChartaVacua\Kernel\Clock\SystemClock;
use ChartaVacua\Kernel\Container\ContainerBuilder;
use ChartaVacua\Kernel\Lifecycle\ComponentLifecycle;
use ChartaVacua\Kernel\Lifecycle\ComponentRecord;
use ChartaVacua\Kernel\Lifecycle\ComponentState;
use ChartaVacua\Kernel\Lifecycle\ComponentStateStore;
use ChartaVacua\Kernel\Lifecycle\KernelBootFailed;
use ChartaVacua\Kernel\Lifecycle\LifecycleErrorCode;
use ChartaVacua\Kernel\Module\DependencyResolver;
use ChartaVacua\Kernel\Module\InvalidManifest;
use ChartaVacua\Kernel\Module\Manifest;
use ChartaVacua\Kernel\Module\ManifestParser;
use ChartaVacua\Kernel\Module\ModuleErrorCode;
use ChartaVacua\Kernel\Module\ModuleException;
use ChartaVacua\Kernel\Module\ModuleInterface;
use ChartaVacua\Kernel\Module\ModuleRegistration;
use ChartaVacua\Kernel\Module\ModuleResolutionFailed;
use ChartaVacua\Kernel\Module\ResolutionCode;
use ChartaVacua\Kernel\Module\ScopedModuleContext;
use ChartaVacua\Kernel\Registry\RegistrySet;
use ChartaVacua\Kernel\Version;

/**
 * Kernel boot with fault isolation (ADR-003, ADR-020 sections 3, 5, 6, 7).
 *
 * Order of {@see boot()}:
 *  1. Recover stale boot markers (their components become Failed).
 *  2. Parse manifests. A core error stops the boot. A non-core error rejects it.
 *  3. New non-core IDs become Discovered then Validated. They are not loaded
 *     until an administrator enables them.
 *  4. Resolve dependencies. Enabled components with a version mismatch become
 *     Incompatible; other resolution issues suspend the component for this boot.
 *  5. Register in order. A non-core Throwable discards its buffer, marks it
 *     Failed and suspends its dependents. A core Throwable stops the boot.
 *  6. Freeze container and registries.
 *  7. Boot in order, with the same rules. A failed or suspended component loses
 *     its services and registry entries.
 *
 * Core components are always active. The kernel never passes a core ID to the
 * resolver as unavailable, and it ignores any state record stored for a core ID.
 * Any core failure surfaces as {@see KernelBootFailed}.
 *
 * Fail closed: a corrupt state store or an unwritable marker directory raises
 * a {@see \ChartaVacua\Kernel\Lifecycle\StateException} and stops the boot.
 * Reports and exceptions carry codes and IDs only, never module exception
 * messages (they may contain values).
 */
final class Kernel
{
    private bool $booted = false;

    /**
     * @param array<string, string> $coreManifests core module ID => path of its `module.json`; the ID comes from the
     *                                             composition root and must equal the one in the manifest
     * @param list<string> $moduleManifests paths of non-core `module.json` files
     * @param ContainerBuilder $services builder, already holding the kernel services owned by `charta/core`
     * @param RegistrySet $registries registries, already defined by the composition root (not frozen)
     * @param int $markerTtl seconds from which a boot marker is stale
     * @param \Closure|null $entrypointFactory `Closure(Manifest): ModuleInterface`; default: `new $entrypoint()` after
     *                                         a class and interface check. It runs under the fault guard for non-core modules.
     */
    public function __construct(
        private readonly array $coreManifests,
        private readonly array $moduleManifests,
        private readonly ComponentStateStore $store,
        private readonly string $stateDir,
        private readonly ContainerBuilder $services = new ContainerBuilder(),
        private readonly RegistrySet $registries = new RegistrySet(),
        private readonly Clock $clock = new SystemClock(),
        private readonly int $markerTtl = 60,
        private readonly string $kernelVersion = Version::VALUE,
        private readonly ?\Closure $entrypointFactory = null,
    ) {}

    /**
     * @throws KernelBootFailed when a core component fails
     * @throws \ChartaVacua\Kernel\Lifecycle\StateException when the state store or marker directory is unusable
     * @throws \LogicException when called twice
     */
    public function boot(): BootedKernel
    {
        if ($this->booted) {
            throw new \LogicException('The kernel boots once per instance.');
        }
        $this->booted = true;

        $coreIds = array_keys($this->coreManifests);
        $lifecycle = new ComponentLifecycle($this->store, $this->clock, $coreIds);
        $markers = new BootMarkers($this->stateDir, $this->clock, $this->markerTtl);
        $guard = new FaultGuard($lifecycle, $markers);

        // 1. Recover.
        $markers->recover($lifecycle, $coreIds);

        // 2. Parse.
        $coreParser = new ManifestParser($coreIds);
        $moduleParser = new ManifestParser([]);
        /** @var array<string, ComponentReport> $report */
        $report = [];
        /** @var array<string, Manifest> $coreById */
        $coreById = [];
        foreach ($this->coreManifests as $id => $path) {
            try {
                $manifest = $coreParser->parseFile($path, $id);
            } catch (InvalidManifest $e) {
                throw new KernelBootFailed($id, 'manifest', $e);
            }
            if ($manifest->id->value !== $id) {
                throw new KernelBootFailed($id, 'manifest');
            }
            $coreById[$id] = $manifest;
        }

        /** @var list<Manifest> $moduleList */
        $moduleList = [];
        foreach ($this->moduleManifests as $index => $path) {
            try {
                $manifest = $moduleParser->parseFile($path, $path);
            } catch (InvalidManifest $e) {
                $this->rejectUnparsable($lifecycle, $report, $e, $index, $coreIds);
                continue;
            }
            if (isset($coreById[$manifest->id->value])) {
                // A non-core manifest cannot take a core ID. The core state is untouched.
                $report[$manifest->id->value . '#' . $index] = new ComponentReport($manifest->id->value . '#' . $index, false, ComponentOutcome::Rejected, ResolutionCode::DuplicateId->value);
                continue;
            }
            $moduleList[] = $manifest;
        }

        // 3. Record new components.
        $states = $this->store->all();
        foreach ($moduleList as $manifest) {
            $id = $manifest->id->value;
            $state = ($states[$id] ?? null)?->state;
            if ($state === null) {
                $lifecycle->discover($id);
                $state = ComponentState::Discovered;
            }
            if ($state === ComponentState::Rejected) {
                $lifecycle->transition($id, ComponentState::Discovered);
                $state = ComponentState::Discovered;
            }
            if ($state === ComponentState::Discovered) {
                $lifecycle->validate($id);
            }
        }
        $states = $this->store->all();

        // 4. Resolve.
        $unavailable = [];
        foreach ($moduleList as $manifest) {
            if (($states[$manifest->id->value] ?? null)?->state !== ComponentState::Enabled) {
                $unavailable[$manifest->id->value] = true;
            }
        }
        try {
            $resolution = (new DependencyResolver())->resolve(
                [...array_values($coreById), ...$moduleList],
                $coreIds,
                $this->kernelVersion,
                array_keys($unavailable),
            );
        } catch (ModuleResolutionFailed $e) {
            throw new KernelBootFailed(implode(',', array_keys($e->issues)), 'resolve', $e);
        }

        /** @var array<string, Manifest> $byId */
        $byId = [];
        foreach ($moduleList as $manifest) {
            $byId[$manifest->id->value] = $manifest;
        }
        foreach ($byId as $id => $manifest) {
            if (isset($unavailable[$id])) {
                $report[$id] = new ComponentReport($id, false, ComponentOutcome::Inactive, null, $states[$id]->state ?? null);
            }
        }
        foreach ($resolution->excluded as $id => $issue) {
            if (!isset($byId[$id]) || isset($unavailable[$id])) {
                continue;
            }
            if ($issue->code === ResolutionCode::Incompatible) {
                $lifecycle->markIncompatible($id, $issue->code);
                $report[$id] = new ComponentReport($id, false, ComponentOutcome::Incompatible, $issue->code->value, ComponentState::Incompatible);
            } else {
                $report[$id] = new ComponentReport($id, false, ComponentOutcome::Suspended, $issue->code->value, ComponentState::Enabled);
            }
        }

        // 5. Register.
        /** @var array<string, ModuleInterface> $modules */
        $modules = [];
        /** @var array<string, true> $dead IDs that failed or are suspended in this boot */
        $dead = [];
        foreach ($resolution->order as $id) {
            $core = isset($coreById[$id]);
            $manifest = $coreById[$id] ?? $byId[$id];
            if (!$core && array_intersect_key($manifest->requires, $dead) !== []) {
                $this->suspend($report, $dead, $id);
                continue;
            }
            if ($core) {
                try {
                    $modules[$id] = $this->register($manifest);
                } catch (\Throwable $e) {
                    throw new KernelBootFailed($id, 'register', $e);
                }
                continue;
            }
            $fault = $guard->run($id, BootPhase::Register, function () use ($manifest, $id, &$modules): void {
                $modules[$id] = $this->register($manifest);
            });
            if ($fault !== null) {
                // The exception message is not copied: it may contain values.
                $lifecycle->markFailed($id, LifecycleErrorCode::RegisterFailed);
                $report[$id] = new ComponentReport($id, false, ComponentOutcome::Failed, LifecycleErrorCode::RegisterFailed->value, ComponentState::Failed);
                $dead[$id] = true;
            }
        }

        // 6. Freeze.
        $container = $this->services->build();
        $this->registries->freeze();

        // 7. Boot.
        foreach ($resolution->order as $id) {
            if (!isset($modules[$id])) {
                continue; // Suspended or failed in the register phase.
            }
            $core = isset($coreById[$id]);
            $manifest = $coreById[$id] ?? $byId[$id];
            if (!$core && array_intersect_key($manifest->requires, $dead) !== []) {
                $this->suspend($report, $dead, $id);
                $container->deactivateOwner($id);
                $this->registries->deactivateOwner($id);
                continue;
            }
            $context = new ScopedModuleContext($id, $manifest->requires, $container);
            if ($core) {
                try {
                    $modules[$id]->boot($context);
                } catch (\Throwable $e) {
                    throw new KernelBootFailed($id, 'boot', $e);
                }
                $report[$id] = new ComponentReport($id, true, ComponentOutcome::Loaded);
                continue;
            }
            $fault = $guard->run($id, BootPhase::Boot, static function () use ($modules, $id, $context): void {
                $modules[$id]->boot($context);
            });
            if ($fault === null) {
                $report[$id] = new ComponentReport($id, false, ComponentOutcome::Loaded, null, ComponentState::Enabled);
            } else {
                $lifecycle->markFailed($id, LifecycleErrorCode::BootFailed);
                $container->deactivateOwner($id);
                $this->registries->deactivateOwner($id);
                $report[$id] = new ComponentReport($id, false, ComponentOutcome::Failed, LifecycleErrorCode::BootFailed->value, ComponentState::Failed);
                $dead[$id] = true;
            }
        }

        return new BootedKernel($container, $this->registries, new BootReport($report));
    }

    /**
     * Registers one module: instantiates it, fills a buffer, then merges the
     * buffer atomically. A Throwable at any point leaves no partial state.
     */
    private function register(Manifest $manifest): ModuleInterface
    {
        $factory = $this->entrypointFactory ?? self::defaultFactory(...);
        $module = $factory($manifest);
        if (!$module instanceof ModuleInterface) {
            throw new ModuleException(ModuleErrorCode::InvalidEntrypoint, 'Entrypoint factory did not return a module.', ['module' => $manifest->id->value]);
        }
        $owner = $manifest->id->value;
        $registration = new ModuleRegistration($owner);
        $module->register($registration);

        // Validate everything first, then add; neither add can fail after its check.
        $this->registries->assertAddable($owner, $registration->contributions());
        $this->services->addAll($registration->definitions());
        $this->registries->addAll($owner, $registration->contributions());

        return $module;
    }

    private static function defaultFactory(Manifest $manifest): ModuleInterface
    {
        $class = $manifest->entrypoint;
        if (!class_exists($class) || !is_subclass_of($class, ModuleInterface::class)) {
            throw new ModuleException(ModuleErrorCode::InvalidEntrypoint, 'Entrypoint is not a module class.', ['module' => $manifest->id->value]);
        }

        return new $class();
    }

    /**
     * @param array<string, ComponentReport> $report
     * @param array<string, true> $dead
     */
    private function suspend(array &$report, array &$dead, string $id): void
    {
        $report[$id] = new ComponentReport($id, false, ComponentOutcome::Suspended, LifecycleErrorCode::DependencySuspended->value, ComponentState::Enabled);
        $dead[$id] = true;
    }

    /**
     * Records a non-core manifest error: Discovered -> Rejected when the ID is
     * readable. A component in another state keeps it: an Enabled or Validated
     * one becomes Failed; others are not loaded anyway.
     *
     * @param array<string, ComponentReport> $report
     * @param list<string> $coreIds
     */
    private function rejectUnparsable(ComponentLifecycle $lifecycle, array &$report, InvalidManifest $e, int $index, array $coreIds): void
    {
        $code = $e->errorCode();
        $id = $e->moduleId;
        if ($id === null || in_array($id, $coreIds, true)) {
            // No readable ID, or a claim on a core ID: nothing to persist.
            $key = $id === null ? 'manifest#' . $index : $id . '#' . $index;
            $report[$key] = new ComponentReport($key, false, ComponentOutcome::Rejected, (string) $code->value);

            return;
        }
        $record = $this->store->get($id);
        if ($record === null) {
            $lifecycle->discover($id);
            $record = new ComponentRecord($id, ComponentState::Discovered, null, $this->clock->now());
        }
        if ($lifecycle->canTransition($id, ComponentState::Rejected) && $record->state === ComponentState::Discovered) {
            $lifecycle->reject($id, $code);
        } elseif ($record->state !== ComponentState::Rejected && $lifecycle->canTransition($id, ComponentState::Failed)) {
            $lifecycle->markFailed($id, $code);
        }
        $report[$id] = new ComponentReport($id, false, ComponentOutcome::Rejected, (string) $code->value, $this->store->get($id)?->state);
    }
}
