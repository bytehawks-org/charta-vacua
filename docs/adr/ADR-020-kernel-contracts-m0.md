# ADR-020: Kernel contracts for M0 (errors, container, manifest, lifecycle)

- **Status:** Accepted
- **Date:** 2026-12-13
- **Requirements:** R03, R09, R14 (acceptance criteria K01–K04, K12)
- **Refines:** [ADR-003](ADR-003-module-lifecycle.md) open points "signatures of the module contracts" and, for core modules, "manifest schema"

## Context

M0 must deliver the kernel bootstrap with configuration, container, registry and lifecycle with fault isolation (Foundation §12, Kernel specification §4). ADR-003 fixed states and transitions but left the contract signatures, the manifest schema and the persistence of component state open. These contracts are public: modules, plugins and custom functions will implement them, so they need a decision before code depends on them (GR-005).

Constraints: no application framework (GR-002), explicit dependencies (GR-003), no service locator in the domain (K04), discovery executes no code, a non-core failure never breaks the application (GR-012, K12). PostgreSQL migrations do not exist yet in M0.

## Decision

### 1. Error model

- `ChartaVacua\Kernel\Error\ErrorCode`: interface implemented by backed string enums. Codes are stable, lowercase, dot-separated and namespaced by owner (`kernel.config.missing_required`, `kernel.lifecycle.boot_failed`). They are never translated.
- `ChartaVacua\Kernel\Error\KernelException`: abstract base class (extends `\RuntimeException`) that carries an `ErrorCode` and a safe context (`array<string, scalar|null>`). The context never contains configuration values, secrets or personal data. The message is a developer diagnostic in English; user-visible text comes from i18n catalogs keyed by the code (ADR-015).
- The existing `InvalidJson` and `InvalidConfiguration` move onto this base. Their public properties stay.

### 2. Container

An own minimal container, about 200 lines, without autowiring, annotations or reflection-based injection.

- Implements PSR-11 `Psr\Container\ContainerInterface` (`psr/container` 2.0.2, MIT, interfaces only) so the composition root and adapters can use a standard type.
- Definitions are explicit factories: `Closure(ServiceResolver): object`, registered with a scope: **singleton** (lifetime of the kernel instance), **request** (dropped by `resetRequestScope()`), **transient** (new instance per resolution).
- Service IDs are strings, normally the FQCN of the contract. Duplicate IDs are rejected, never overwritten.
- Resolution detects circular dependencies and fails with `kernel.container.circular_dependency`, listing the chain of IDs.
- The container is frozen after registration. Definitions cannot be added at runtime.
- `resetRequestScope()` drops request instances and calls `ResetsState::reset()` on every instantiated singleton that implements it.
- The container is passed only to factories. Domain code and modules receive their dependencies through constructors; `ModuleContext` does not expose the container.

**Alternative:** PHP-DI 7 (MIT). Pro: mature, autowiring, compiled container. Con: autowiring and attribute magic hide dependencies; larger surface; harder to roll back per-module definitions. Rejected for KISS and explicitness. Revisit if container performance becomes a measured problem.

### 3. Module contracts

```php
interface ModuleInterface
{
    /** Declares services and contributions. No I/O, no business operations. */
    public function register(ModuleRegistration $registration): void;

    /** Starts the module after all registries are validated and frozen. */
    public function boot(ModuleContext $context): void;
}

final class ModuleRegistration   // staging buffer, one per module
{
    public function singleton(string $id, \Closure $factory): void;
    public function requestScoped(string $id, \Closure $factory): void;
    public function transient(string $id, \Closure $factory): void;
    public function contribute(string $registry, string $key, mixed $value): void;
}

interface ModuleContext
{
    public function moduleId(): string;
    /** Resolves a service the module declared it depends on. */
    public function service(string $id): object;
}
```

- **Transactional registration.** Each module registers into its own `ModuleRegistration` buffer. The kernel merges the buffer into the container and the registries only if `register()` returns without throwing and the buffer has no collision. A failed module therefore leaves no partial contribution, and "roll back its registry contributions" (ADR-003 rule 2) is a discard of the buffer.
- **Named registries.** `contribute()` targets a registry that the kernel or a core module defines (for example routes, listeners, i18n catalog paths, later shortcodes). Keys are namespaced by the contributing module ID. Collisions are rejected. All registries are frozen before boot.
- `ModuleContext::service()` resolves only services that the module owns or that are public services of its declared dependencies. Other IDs fail with `kernel.module.service_not_visible`. This is a guard against accidental coupling, not a security boundary: in-process code is trusted (ADR-008).
- `ResetsState` and `LifecycleHooks` stay as in the Kernel specification. `LifecycleHooks` is not called in M0: install and upgrade operations arrive with migrations (M1) and the extension lifecycle (M5).

### 4. Manifest v1 (`module.json`)

```json
{
  "manifest": 1,
  "id": "charta/content",
  "version": "0.1.0",
  "kind": "module",
  "entrypoint": "ChartaVacua\\Content\\ContentModule",
  "requires": {
    "charta/core": "^0.1",
    "charta/i18n": "^0.1"
  }
}
```

- Parsed with `StrictJsonDecoder` (ADR-019). Unknown keys are rejected in v1; extensions to the schema increase `manifest`.
- `id`: `vendor/name`, lowercase ASCII, `[a-z0-9]+(-[a-z0-9]+)*` on both sides. The vendor `charta` is reserved for core modules.
- `version`: SemVer 2.0.0. `requires` maps IDs to constraints; `charta/core` is the kernel version (`Version::VALUE`).
- `kind`: `module` in M0. `plugin`, `theme` and `custom` are reserved for M5 (with ADR-008: integrity, signatures, permissions, personal data categories).
- `entrypoint`: FQCN of a class that implements `ModuleInterface` and has a constructor without required arguments. Discovery never loads this class; the kernel instantiates it only at the register phase of an Enabled component.
- **Core status comes from the source, not from the manifest.** Core modules are listed by the composition root. A manifest outside that list cannot claim the `charta/` vendor.
- Version constraints use `composer/semver` 3.6.0 (MIT, maintained by the Composer project, no runtime dependencies). Already present in the dev graph.

**Alternative:** an own constraint parser supporting only `^`, `~` and exact versions. Pro: no dependency. Con: constraint semantics are easy to get subtly wrong, and Composer users expect Composer semantics.

### 5. Dependency resolution

- Built from manifests only, before any code runs.
- Stable topological order: dependencies first; ties ordered by ID. Core modules always precede non-core modules. A core module cannot depend on a non-core module (rejected at resolution).
- A cycle rejects every component in the cycle (`kernel.module.dependency_cycle`). A missing or disabled dependency suspends the dependent component; an unsatisfied version constraint sets **Incompatible**.

### 6. Fault isolation (refines ADR-003 rule 4)

ADR-003 rule 4 describes a single boot marker. Under PHP-FPM several requests boot at the same time, so another request's marker would look stale and would quarantine a healthy component. This ADR replaces it with two mechanisms:

1. **Shutdown handler (primary).** The kernel keeps the ID of the component it is registering or booting. A function registered with `register_shutdown_function` checks `error_get_last()`. If a fatal error occurred while a non-core component was current, it records that component as **Failed** (`kernel.lifecycle.fatal_error`). PHP runs shutdown functions after fatal errors, including memory exhaustion and `max_execution_time`; the kernel reserves a small memory buffer and frees it first.
2. **Per-attempt marker (fallback).** For crashes that skip shutdown functions (segmentation fault, `SIGKILL`), the kernel writes one marker file per boot attempt (`var/state/boot/<random>.json` with the component ID and a timestamp) and deletes it after the component booted. A marker older than a configurable threshold (default 60 seconds, `CHARTA_LIFECYCLE__MARKER_TTL`) quarantines its component on the next boot.

A core component that fails by any path stops the boot with `kernel.lifecycle.core_failed`. HTTP entrypoints answer 503 without details; the CLI prints the code and component ID.

### 7. Component state store (M0)

- Port `ComponentStateStore`: read all states, write one state with a reason code and a timestamp.
- M0 adapter: one JSON file (`var/state/components.json`), written atomically (temporary file + `rename`) under an exclusive `flock`. Read with `StrictJsonDecoder`.
- A database adapter with audit records replaces it when migrations exist (M1 for core state, M5 for the full extension lifecycle). The port does not change.
- `var/` is outside `public/`, is runtime data and is not committed.

## Consequences

- Two new runtime dependencies, both MIT and small: `psr/container` (interfaces) and `composer/semver`.
- Modules cannot leave partial registrations; a failure is a discard plus a state change.
- The file state store needs a writable `var/state/` directory in every hosting profile (input for ADR-009).
- Tests: every state transition reachable in M0, throwing `register()` and `boot()`, collision rollback, cycle and missing dependency, incompatible constraint, fatal error in a child PHP process (shutdown path), stale marker, concurrent boots that must not quarantine each other.

## Threat and portability notes

- The state file and markers are integrity-relevant: an attacker with write access to `var/state/` could disable components. This is equal to code write access in the hosting model and is recorded in the threat model.
- No database feature is used. Nothing here is PostgreSQL-specific.

## Open points

- HTTP and CLI entrypoints (PSR-7/15 implementation choice) are a separate decision, next epic.
- Admin notification on quarantine (ADR-003 open point) stays open.

## Maintainer approval

Approved by the maintainer on 2026-12-13.
