# Charta Vacua — Kernel Specification v0.2

> An experimental open-source CMS framework. Inspired by WordPress. Designed for decades to come.

**Status:** technical proposal derived from Foundation v0.3 — 13 December 2026
**License:** Apache-2.0
**References:** [Foundation v0.3](CHARTA-VACUA-FOUNDATION-v0.3.md), requirements R01–R17, [ADRs](adr/README.md)
**Supersedes:** v0.1 (Italian original kept in [`archive/`](archive/KERNEL-SPECIFICATION-v0.1.it.md))

The Foundation and the accepted ADRs are binding. New details in this document are proposals. They need an ADR before contracts are frozen. MUST is a necessary condition of the proposed design; SHOULD is a preference that can be waived with a reason; MAY is a possibility. Examples are not implemented APIs.

## 1. Purpose and non-goals

The kernel is the minimal application runtime. It is not a general-purpose CMS and not a Laravel clone. It handles composition, configuration, lifecycle, service registration and component orchestration. It knows nothing about articles, pages, layouts, editorial identities or SQL schemas. PHP 8.5+, strict typing and strict OOP; KISS wins over multiplying abstractions. Composer and PSR interfaces are allowed. Maintained specialized components are preferred to rewriting sensitive protocols or primitives. No ORM or general-purpose application framework.

Single-site and single-tenant in the current phase. No remote marketplace, no WordPress compatibility, no mandatory microservices. The kernel must not become a separate general-purpose project before a proven need.

## 2. Boundaries and dependencies

```mermaid
flowchart TD
  ROOT[Composition root] --> K[Kernel]
  ROOT --> AD[Concrete adapters]
  ROOT --> MOD[Functional modules]
  HTTP[HTTP and CLI adapters] --> APP[Application contracts]
  MOD --> APP
  APP --> DOM[Domain models]
  APP --> PORT[Infrastructure ports]
  AD -. implements .-> PORT
  K --> KC[Kernel contracts]
  MOD --> KC
```

The composition root is the only place where implementations are assembled. The domain depends on PHP and the contracts it needs, never on PDO, HTTP, superglobals or the container. Dependencies between modules go through declared public contracts, not internal classes. Adapters depend on ports, not the reverse. The diagram shows conceptual dependencies and does not require one package per node.

| Component | Responsibility | Exclusions |
| --- | --- | --- |
| Kernel | boot, registration, lifecycle, fault isolation, request reset, shutdown | business logic, SQL |
| Configuration | schema, validation, source resolution | secrets in the repository |
| Container | explicit DI, scopes and factories | service locator in the domain |
| Registry | identification of modules and contributions | indiscriminate loading |
| Events | typed dispatch | implicit distributed reliability |
| Jobs | queue port, scheduler, triggers | network calls inside transactions |
| HTTP | routing, middleware, error mapping | client-side-only authorization |
| CLI | administrative operations, recovery and diagnostics | bypassing invariants |
| Application modules | use cases and policies | access to tables owned by others |

## 3. Initial layout

```text
bootstrap/
  application.php
config/
public/
  index.php
bin/
  charta
packages/
  contracts/src/
  kernel/src/
    Bootstrap/
    Configuration/
    Container/
    Error/
    Lifecycle/
    Module/
    Registry/
    Events/
  http/src/
  i18n/src/
modules/
  content/src/
tests/
  unit/
  contracts/
  integration/
  security/
```

Create only the directories the first increment needs. The other packages of the Foundation layout (`extensions`, `shortcode`, `storage`, `jobs`, identity and authorization modules, frontends) are created in their milestone. Proposed namespace `ChartaVacua\`; PSR-4 autoload through Composer. Separable packages in one monorepo at first. `public/` is the only document root; sensitive configuration, custom code, vendor and runtime data are not public. Production code is read-only where the hosting profile allows it (see ADR-008 for UI installation).

## 4. Bootstrap and lifecycle

```mermaid
flowchart TD
  A[Entrypoint] --> B[Validate environment and configuration]
  B --> C[Check boot marker, quarantine crashed components]
  C --> D[Read manifests of installed components]
  D --> E[Check compatibility, resolve enabled dependency graph]
  E --> F[Register core, then non-core with fault isolation]
  F --> G[Validate and freeze registries]
  G --> H[Boot enabled components with fault isolation]
  H --> I[Dispatch HTTP or CLI use case]
  I --> J[Reset request-scoped state]
```

Configuration: versioned defaults, installation configuration, environment overrides; documented precedence, typed values and fail-fast on errors. No secrets in diagnostic messages. Discovery executes no unapproved code. Stable topological order; conflicts and cycles detected before boot. Registration is separate from execution. No implicit database writes in constructors or during discovery. Migrations run only through explicit, authorized operations.

**Fault isolation** ([ADR-003](adr/ADR-003-module-lifecycle.md)):

- A failure of a core module is fatal. The kernel serves no partial application and enters the administrative recovery mode. Recovery is a separate administrative mode, never an anonymous endpoint.
- A `\Throwable` thrown by a non-core component during register or boot sets it to Failed. The kernel rolls back its registry contributions and continues the boot without it. Components that depend on it are suspended.
- Uncatchable fatal errors are handled with a boot marker. The kernel records which component it is booting. The next request quarantines the component named by a stale marker. ADR-020 §6 makes a shutdown handler the primary path; the marker is the fallback for crashes that skip shutdown functions.
- A compatibility mismatch with the installed core or a dependency sets Incompatible. The kernel reads only declared metadata for this check.

The component states are stored by a `ComponentStateStore` port. In M0 the adapter is one JSON file, `components.json`, in a state directory that the caller provides. M1 keeps this adapter: the recovery commands must work when the database is unreachable. A database adapter, needed for deployments with several application nodes, is an open point for a later decision. The port and file format are defined in [ADR-020 §7](adr/ADR-020-kernel-contracts-m0.md#7-component-state-store-m0).

Scopes: singleton for the lifetime of the kernel instance, request for request data, transient only when useful. Persistent workers (job workers, long-running PHP runtimes) reset context, transactions and request-scoped references between requests and jobs, and do not assume a process restart. No mutable global container.

```php
<?php
declare(strict_types=1);

/** Registers services and contributions without executing business operations. */
interface ModuleInterface
{
    /** Declares services and contributions. Must not perform I/O or business operations. */
    public function register(ModuleRegistration $registration): void;

    /** Starts an enabled module after the registries have been validated and frozen. */
    public function boot(ModuleContext $context): void;
}

/**
 * Optional. Implemented by services that hold request-scoped state.
 * The kernel calls reset() after each request or job in persistent runtimes.
 */
interface ResetsState
{
    public function reset(): void;
}

/**
 * Optional. Code hooks that run after the declarative migrations of an operation,
 * under the administrative lock. Each hook must be idempotent.
 */
interface LifecycleHooks
{
    public function afterInstall(LifecycleContext $context): void;

    public function afterUpgrade(LifecycleContext $context, string $fromVersion): void;

    public function beforeUninstall(LifecycleContext $context): void;
}
```

`ModuleRegistration` and `ModuleContext` are defined in [ADR-020 §3](adr/ADR-020-kernel-contracts-m0.md#3-module-contracts) and implemented in M0. They do not expose the container, connections or secrets. `ModuleContext::service()` resolves only the module's own services and public services of its declared dependencies. `LifecycleContext` and `LifecycleHooks` are not implemented in M0; they arrive with migrations (M1) and the extension lifecycle (M5). The composition root can use PSR-11, and must not pass it to domain entities. Modules have no shutdown hook. The kernel releases its own resources at shutdown, and `ResetsState` covers state between requests.

## 5. Modules and extensions

A declarative JSON manifest (`module.json`, `extension.json`) declares a namespaced ID, version, kind, entrypoint, dependencies, compatibility, contributions, required permissions, database capabilities and personal data categories. The final format is defined by ADR-003 and ADR-008. Schema validation and dependency resolution run without executing the package. The core reserves its namespaces. Collisions are rejected, never resolved by silent overwrite.

M0 implements manifest version 1 as defined in [ADR-020 §4–§5](adr/ADR-020-kernel-contracts-m0.md#4-manifest-v1-modulejson). Version 1 accepts only `kind: "module"` and rejects unknown keys. Its `requires` map uses Composer constraint semantics (`composer/semver`). The `charta/` vendor is reserved for core modules, and the composition root lists them. The kernel does not scan directories yet. The caller passes the manifest paths. A new non-core manifest moves from Discovered to Validated and runs only after an explicit `install` and `enable`.

```mermaid
stateDiagram-v2
  [*] --> Discovered
  Discovered --> Validated
  Discovered --> Rejected
  Validated --> Installed
  Installed --> Enabled
  Enabled --> Disabled
  Disabled --> Enabled
  Installed --> Uninstalled
  Disabled --> Uninstalled
  Uninstalled --> Installed
  Enabled --> Incompatible
  Incompatible --> Enabled
  Incompatible --> Disabled
  Validated --> Failed
  Enabled --> Failed
  Failed --> Disabled
  Failed --> Enabled
  Uninstalled --> [*]
```

The complete state table and the transition rules are in [ADR-003](adr/ADR-003-module-lifecycle.md).

Installation and upgrade run under an administrative lock. Version, integrity, license, dependencies, migrations and compatibility are checked before enabling. A disabled, failed or incompatible extension registers no routes, listeners, jobs, blocks or shortcodes. Disabling a dependency of other components needs an explicit plan. A failure leaves a consistent, recoverable state. Uninstall keeps data; purge is separate, confirmed, authorized and checks ownership.

Installation from the admin UI works like WordPress, as a privileged code deployment with safeguards ([ADR-008](adr/ADR-008-extension-trust-distribution.md)). There is no download or execution of code during a public request.

### 5.1 Custom functions

Directory `extensions/custom/` with a JSON manifest and an explicit entrypoint class: an opt-in entrypoint for local adaptations, independent of the theme. OOP classes and typed callables register actions, filters and shortcodes. They use the same registry and lifecycle as extensions, not a second engine. The recovery CLI can disable loading before the normal bootstrap. Web PHP editors, `eval`, executable uploads and code stored as content are forbidden. Custom code and PHP themes are trusted; manifest permissions are not a sandbox.

### 5.2 Events, actions and filters

Immutable, typed events with an identifier, a version and minimal context; listeners ordered deterministically, without hidden dependencies. Actions perform behavior; filters return a value that conforms to the contract and do not alter security policy. Events that represent a commit are dispatched after commit or written to the outbox in the same transaction. No exactly-once promise; asynchronous handlers are idempotent. A third-party listener cannot decide whether a core deletion is authorized. Each hook has a defined error policy. Exceptions from a non-core listener are logged with the component ID. The policy defines whether the listener is skipped or the operation fails, and exceptions are never swallowed silently.

### 5.3 Jobs and scheduling

See [ADR-017](adr/ADR-017-background-jobs.md). The kernel provides a job queue port and a scheduler. Default adapter: a database-backed queue. Triggers: system cron (`bin/charta jobs:run`), a WordPress-like pseudo-cron after the response of a web request (bounded, locked, can be disabled), or a long-running worker (`bin/charta jobs:work`). Handlers are idempotent; delivery is at least once. The port allows external brokers (NATS JetStream first, after 1.0) without changes to handlers.

## 6. HTTP, CLI and Swagger (R01)

Minimal PSR-7/15/17 components, simple routing, PSR-18 for HTTP clients where needed. No rewrite of HTTP parsers or complex protocols. Proposed pipeline: request normalization and correlation ID, size limits, routing, authentication, authorization per operation and resource, parsing and validation, use case, serialization and error mapping. CSRF protection for browser sessions and explicit CORS; protections run before any mutating action. External errors have no stack trace, a stable code and a localized message. 401, 403 and 404 follow an anti-enumeration policy. Rate limits on login and sensitive operations.

`/api/v1` proposed. The OpenAPI document is **generated** from module fragments into `docs/api/openapi.json` and validated in CI ([ADR-010](adr/ADR-010-openapi.md)). Swagger UI serves the assembled document (M2). Administrative endpoints are documented and reachable according to policy; Swagger grants no privileges. No persistent tokens and no mutating endpoint called automatically. CI compares routes, schemas, security declarations and observed responses with the document. A breaking change needs an ADR and a versioning or deprecation strategy. The CLI and the classic PHP renderer reuse use cases, make no artificial HTTP calls and never skip authorization.

**M0 implementation (ADR-022, status: implemented for the local runtime).** The entrypoints are `public/index.php` (HTTP front controller), `bin/charta` (CLI) and the composition root `bootstrap/application.php`. HTTP uses nyholm/psr7 and PSR-15 middleware with an own router and emitter. Pipeline order: correlation ID, locale, error mapping, body size limit, routing, dispatch. Routes come from the registry `http.routes`, so a disabled or failed module adds none. Errors are RFC 9457 `application/problem+json` with a stable code and a localized title, and never carry messages, traces or paths. Health endpoints: `/healthz` (no boot) and `/readyz`. The CLI exits with 0, 1, 2 or 78, and the `component:*` recovery commands run without booting non-core modules. M0 generates and validates the OpenAPI 3.1 document for the core routes (`docs/api/openapi.json`, ADR-010 revision 2). Not in M0: authentication, CSRF, CORS, rate limits, authorization slots (reserved for M2), `/api/v1`, and Swagger UI. The hosting profiles are defined in [ADR-009](adr/ADR-009-hosting-profiles-updates.md); the hardened profiles are delivered in M6.

**M1 implementation (ADR-024, status: in progress).** The pipeline had an exposure guard before routing (`http.api.unauthenticated_local`, which answered `403 http.api_disabled` on every `/api` path). M2 removed it: authentication, CSRF and Origin checks now run before routing (ADR-025). The content module adds eight operations under `/api/v1`, with OpenAPI fragments in `packages/content/openapi/`, and the `content:*` CLI commands. `/readyz` now checks the database, because `charta/content` ships a core migration. The composition root and the component state store are unchanged: the state store is still the JSON file of M0. See the [README](../README.md#local-api) for operations and configuration.

## 7. Identity, RBAC and context (R11–R12)

The identity and authorization modules are separate from the kernel. The kernel receives a verified principal and never interprets passwords or SAML assertions. Requirements are in [ADR-007](adr/ADR-007-identity-authentication-rbac.md): local login with `password_hash` and `password_verify` (Argon2id preferred), secure sessions, revocation, rate limiting, single-use recovery tokens (M2). SSO is post-1.0: OIDC Authorization Code + PKCE and SAML 2.0, each through a maintained library; account linking by issuer and subject, never by email alone; group mapping controlled by local policy, no automatic elevation.

RBAC is deny by default: namespaced permissions, explicitly assigned roles, server-side checks per resource and operation, ownership and visibility as additional policies. Public interfaces never accept a role declared by the client as authorization proof. Negative tests for escalation, IDOR, revocation and cross-resource access. A typed request-scoped context carries the principal, the locale and the correlation ID. Boundaries for a future site or tenant are prepared without fake tenant IDs, tenant filters or multisite administration (ADR-005, post-1.0).

**M2 status (2026-12-18).** Implemented in `packages/identity` ([ADR-026](adr/ADR-026-rbac-audit-m2.md)): the `Authorizer` contract with `RbacAuthorizer`, which is called by the use cases, not by the HTTP or CLI layers; the permission registry `auth.permissions`; the audit sources registry `audit.sources`. The event and filter API of section 5.2 is not implemented, so no listener can change an authorization decision yet.

**API documentation status (2026-12-18).** `/api/openapi.json` serves the core document plus the fragments of the active extensions; a failing extension fragment is excluded and logged, and the rest is served. `/api/docs` serves Swagger UI with vendored assets. Both need `core.api_docs.read` (granted to `admin`) unless `http.api_docs.public` is `true` (default `false`). This section has no configuration table; the keys are listed in [README.md](../README.md). See [ADR-010](adr/ADR-010-openapi.md) revision note.

## 8. Shortcodes and rendering (R03–R05)

Shortcodes ([ADR-013](adr/ADR-013-custom-functions-shortcodes.md)) are WordPress-style inline macros inside the text of content blocks, expanded at render time. One registry for core and custom shortcodes: namespaced ID, attribute schema, handler, policy, typed output. A deterministic parser with limits on input, nesting, expansion and recursion. Unknown source text is kept. Preview reports the error and executes no code. `eval`, arbitrary SQL and handlers chosen by class name from content are forbidden. Output is safe HTML plus a structured representation for independent frontends. Caching only with explicit dependencies and variants. The `[cv:gallery]` syntax is illustrative, to be confirmed by RFC.

Frontends ([ADR-014](adr/ADR-014-frontends-rendering.md)): Studio and the public website are Next.js applications with Tailwind CSS. They are pure API clients. The classic PHP renderer serves WordPress-like themes. Content documents, layout documents, design tokens, blocks and rendered artifacts are separate. The JSON block format is proposed, versioned and migratable; schema and conformance fixtures come from ADR-006. Blocks have a schema, an editor and renderers, and the backend never depends on React. Protected preview, atomic publishing of revisions, incremental rendering, per-revision cache and selective invalidation. Semantic HTML, accessibility, compact DOM, deduplicated CSS, JS only when needed; no editor runtime on the public site. Semantic parity between the Next.js and classic renderers is verified with fixtures. Numeric budgets come after a reproducible baseline. The block editor is an M4 deliverable and the Full Site Visual Editor is post-1.0; neither is a kernel responsibility.

## 9. I18n and observability (R14)

See [ADR-015](adr/ADR-015-i18n.md). The i18n package is part of M0. Strict UTF-8 JSON catalogs, one namespace per owner, BCP 47 locales, explicit fallback, ICU through `ext-intl`. Duplicate keys are rejected by a maintained parser (ADR-019), because `json_decode` alone would silently keep the last duplicate. Placeholders, plurals and overrides are validated. No hardcoded user text. API error codes are stable and language-independent. The request context carries the locale. Locale is distinct from site and tenant. Right-to-left support is verified by tests; locale-specific number and date formats get tests when the first formatted output appears. Content translation belongs to the content module from M1.

**M0 implementation** ([ADR-021](adr/ADR-021-i18n-catalogs.md), package `packages/i18n`):

- **Catalog files:** `<module root>/locales/<locale>.json`, format `{"catalog": 1, "locale": "it", "messages": {"key": "pattern"}}`. Strict JSON. Unknown top-level keys are rejected. The file name must equal `locale`, in canonical BCP 47 case. Locales are `language[-script][-region]` only: no variants, extensions or private use. Message keys have exactly four segments, `<module>.<component>.<kind>.<id>`, each `[a-z0-9_]+`, at most 128 bytes. The kind is `info`, `warning`, `error` or `label`, and the first segment must match the owner module name ([ADR-021](adr/ADR-021-i18n-catalogs.md), revision 2). Each value is an ICU MessageFormat pattern that must compile. Arguments are named. Numbered arguments are rejected. A file is at most 1 MiB.
- **Owners:** the namespace of a catalog is the module ID. Core catalogs come from the composition root. A non-core module contributes its directory to the registry `i18n.catalogs` with key `default`. The path must resolve inside the module root. Catalogs of Disabled, Failed or Incompatible modules are not loaded.
- **Source rules:** every owner needs an `en` catalog. Other locales may omit keys, but may not add keys, and must use the same argument names as `en`. Duplicate locales for one owner are rejected.
- **Translation:** `Translator::translate()` takes an owner, a key, named arguments and an optional locale. `translateError()` takes an `ErrorCode` and uses the derived key `<module>.<component>.error.<rest>` in the catalog of `$code->owner()`. For example, `http.not_found` gives `core.http.error.not_found` (ADR-021 revision 2). The result is plain text; the caller escapes it. Lookup follows the chain: requested locale, its truncations (`pt-BR`, `pt`), the default locale and its truncations, then `en`. The message is formatted with the rules of the locale that provided it.
- **Failures never throw at render time:** a missing key returns the key (for errors, the code value). A format failure returns the key. Both call `MissingMessageReporter`, whose default implementation drops the report. Reports carry names and codes only, never argument values or patterns. A catalog file that exists but is invalid throws `InvalidCatalog`.
- **Negotiation:** `LocaleNegotiator::fromAcceptLanguage()` reads an `Accept-Language` header. A header longer than 512 bytes gives the default locale. Only the first 32 entries are read. Entries with `q=0` or an invalid tag are skipped. A wildcard or no match gives the default locale.
- **Direction:** `TextDirection::forLocale()` returns `Rtl` for a right-to-left script subtag. Without a script, the language decides from a fixed list (for example `ar`, `he`, `fa`, `ur`). Everything else is `Ltr`.
- **Lint test:** `tests/unit/I18n/RepositoryCatalogsTest.php` runs `CatalogSetValidator` over every catalog in `packages/*/locales` and `modules/*/locales` and checks that every kernel error code has `en` and `it` messages. The test runs with `composer test`, so it is the catalog check in the local verification matrix.

Not in M0: authorized message overrides (ADR-021 §5), a compiled catalog cache, logging of reports, and the request-context locale (ADR-022). The keys `i18n.default_locale` and `i18n.supported_locales` named in ADR-021 §4 are not read by code yet; the default locale is a constructor argument.

PSR-3 structured logs, correlation ID, redaction of secrets and personal data; optional OpenTelemetry metrics and tracing. No mandatory remote telemetry. Liveness does not depend on external services. Readiness reports that the application cannot serve requests (including an incompatible schema) without revealing configuration. Behavior with the database unavailable is tested.

## 10. Initial acceptance criteria

| ID | Check |
| --- | --- |
| K01 | Reproducible HTTP and CLI bootstrap; invalid configuration fails safely. **M0: implemented** for the local runtime (ADR-022): `public/index.php`, `bin/charta` and `bootstrap/application.php` share one composition root. Invalid configuration gives HTTP 503 with a fixed body and CLI exit 78, and no values are shown. The production hosting profile is open (ADR-009). |
| K02 | Circular dependencies, duplicate IDs and incompatible versions are rejected. **M0: implemented.** For non-core components, cycles, duplicate IDs and missing dependencies exclude the affected components. An unsatisfied version constraint sets the component to Incompatible. A duplicate or unavailable core ID stops the boot (ADR-020 §5). |
| K03 | Disabled, failed and incompatible components execute no contributions; CLI recovery verified. **M0: implemented.** Only Enabled components boot, so Disabled, Failed and Incompatible ones contribute nothing (routes checked for Disabled and Failed; Incompatible covered by the kernel boot tests). The `component:*` commands work while a module breaks the boot, and they never boot non-core modules (ADR-022 section 5). |
| K04 | The container is not reachable from domain models; no circular dependencies. **M0: implemented at kernel level.** Circular resolution fails with `kernel.container.circular_dependency`, and `ModuleContext` exposes only `service()`. Domain models do not exist yet. |
| K05 | Generated HTTP contract and Swagger validated; errors without sensitive information. **M0: partial.** Error responses carry no sensitive information (tested with a throwing handler: no message, trace or path). M0 generates and validates the OpenAPI document for the core routes (`docs/api/openapi.json`, ADR-010 revision 2). Not in M0: Swagger UI (M2) and the observed-response checks for extension operations (none exist yet). |
| K06 | RBAC deny by default and server-side checks; the pre-auth slice is not public |
| K07 | JSON catalogs verified, duplicate keys rejected, fallback and plurals tested. **M0: implemented** (ADR-021): catalog format and repository-wide validation, strict parsing, locale fallback chain, plural tests for `en`, `it`, `ar` and `pl`. Authorized overrides are not in M0 (ADR-021 §5). |
| K08 | Worker and request scopes without contamination between requests or jobs |
| K09 | No direct access to core repositories from public extension contracts |
| K10 | Core and custom shortcodes tested with malicious input and disabling |
| K11 | Preview and publish tests; semantic renderer parity on fixtures |
| K12 | A throwing or fatal-erroring non-core component is quarantined and the application keeps serving requests. **M0: implemented at kernel level.** A throwing or fatal non-core component is marked Failed, and the boot completes without it. Child-process tests cover the fatal and SIGKILL paths. Request serving needs an HTTP entrypoint, which is not in M0. |
| K13 | Jobs run through cron, pseudo-cron and worker triggers with idempotent handlers and locks |

Milestones follow the [Foundation roadmap](CHARTA-VACUA-FOUNDATION-v0.3.md#12-incremental-roadmap-and-definition-of-done). For the kernel: M0 delivers bootstrap, configuration, container, registry, lifecycle with fault isolation (K01–K04, K07, K12) and CI. M1 delivers the content slice with CLI, local API, i18n and generated OpenAPI (K05). M2 delivers security, local identity and RBAC (K06). SSO is post-1.0. M3 delivers jobs (K13). M4 delivers the frontends (K11). M5 delivers the extension lifecycle, custom functions and shortcodes (K09, K10). Do not implement the whole table before validating the first slice.

## 11. Open ADRs

ADR-003 contract signatures and manifest schema; ADR-005 future tenancy (post-1.0); ADR-006 block and mark catalogues and layout model; ADR-007 sessions, logout, MFA; ADR-008 package format and signatures; ADR-009 archive signatures, release feed and shared-hosting minimums; ADR-010 breaking-change detection and the deployment document (M2); ADR-013 shortcode syntax; ADR-014 admin static export; ADR-015 key conventions; ADR-017 job payload format. Concrete libraries, manifest format, exact endpoints and contract signatures still need validation. This specification contains no implementation or benchmark.
