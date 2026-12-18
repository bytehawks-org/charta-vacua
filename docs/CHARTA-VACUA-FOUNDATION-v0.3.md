# Charta Vacua — Foundation v0.3

> An experimental open-source CMS framework. Inspired by WordPress. Designed for decades to come.

**Status:** Foundation requirements approved; revised after maintainer review — 13 December 2026
**Scope:** foundational specification, operational guardrails and preliminary roadmap
**Project:** ByteHawks / Charta Vacua
**Supersedes:** Foundation v0.2 (Italian original kept in [`archive/`](archive/CHARTA-VACUA-FOUNDATION-v0.2.it.md))
**Decisions:** [Architecture Decision Records](adr/README.md)

## 1. Abstract

Charta Vacua is an experimental, open-source, modular publishing framework. It is independent of presentation and persistence technologies. It takes inspiration from the accessibility and extensibility of WordPress without reproducing its architecture, data model, APIs or application compatibility.

The project uses modern PHP, a project-owned microkernel and a modular monolith. It has no structural dependency on general-purpose frameworks. It uses established specialized components where they reduce risk or non-distinctive work. The architecture is API-first and headless-first. Next.js and Tailwind CSS are the native frontends for both the public website and the administration. A classic PHP renderer remains available for theme developers who prefer a WordPress-like approach.

The system favors explicit contracts, structured content, community extensions, data portability and native database capabilities. PostgreSQL is the only engine until 1.0. MySQL and MariaDB are post-1.0 targets, and the design stays portable to them. Internationalization, security, observability, reproducible deployment and maintainability are project requirements from the first increment.

## 2. Principles and boundaries

- **MUST:** versioned APIs, modules with explicit responsibilities, declared dependencies, conformance tests, reproducible migrations, separation of domain and infrastructure, i18n from the first increment.
- **SHOULD:** prefer interoperable standards and simple implementations, explicit SQL, replaceable dependencies, compatibility with PHP hosting and containers.
- **MAY:** optimize engine-specific adapters, introduce external queues, external search engines and alternative frontends, when justified.
- **MUST NOT:** use Laravel or Symfony as the application foundation, depend on a general-purpose ORM for the domain, expose internal tables as APIs, require Node.js for the backend, promise untested compatibility, reimplement cryptographic primitives.

Non-goals before 1.0: WordPress plugin compatibility, microservices, a remote extension marketplace, federation, MySQL and MariaDB support, Full Site Visual Editor, multisite and multitenant. Multisite, multitenant and the Full Site Visual Editor are approved roadmap goals. Current choices must not prevent them.

## 3. Architecture

```mermaid
flowchart TD
  ADM[Next.js admin - Studio] --> HTTP[HTTP API / OpenAPI]
  WEB[Next.js public frontend] --> HTTP
  CL[Classic PHP renderer] --> APP[Application contracts]
  HTTP --> APP
  APP --> MOD[Functional modules]
  MOD --> K[Microkernel: lifecycle, registry, events, configuration]
  MOD --> PORT[Infrastructure ports]
  AD[Infrastructure adapters] -. implements .-> PORT
  AD --> PDO[PDO / selected libraries]
  PDO --> PG[(PostgreSQL)]
  AD --> FS[(Local or S3-compatible storage)]
  AD --> Q[Job queue: database now, NATS later]
```

The diagram shows logical flows. Code dependencies point to contracts, not to concrete implementations. The bootstrap is the composition root and registers the adapters. The kernel knows nothing about users, articles or taxonomies. The classic renderer uses the same application services as the API, without artificial internal HTTP calls.

### 3.1 Layers

| Layer | Responsibility |
| --- | --- |
| Contracts | Public interfaces, DTOs, errors, versioned events |
| Kernel | Bootstrap, container, configuration, registry, lifecycle |
| Domain | Entities, value objects, invariants and business rules |
| Application | Use cases, authorization, transaction boundaries |
| Infrastructure | PDO, storage, cache, queue and telemetry adapters |
| Presentation | HTTP, CLI, renderers and independent frontends |

Modules do not depend on controllers, PDO, superglobals or other modules' implementations in their domain. A module can have its own persistence adapter. Contracts never import infrastructure implementations.

## 4. Stack and dependencies

See [ADR-001](adr/ADR-001-runtime-baselines.md).

| Component | Minimum | CI | Status |
| --- | --- | --- | --- |
| PHP | 8.5 | 8.5, 8.6 | Supported |
| PostgreSQL | 18 | 18, 19 | Supported, only engine before 1.0 |
| MySQL | 9.7 LTS | — | Post-1.0 target |
| MariaDB | 12.3 LTS | — | Post-1.0 target |

Composer and PSR-4, PDO, native extensions (including `ext-intl`), PHPUnit, PHPStan; REST and OpenAPI; Next.js, React, TypeScript and Tailwind CSS for the frontends. A version is declared supported only after CI passes on it. Releases without security support are not recommended in production.

| Component | Strategy |
| --- | --- |
| Kernel, lifecycle, content engine | Project-owned |
| Persistence, migrations, data transfer | Project-owned on top of PDO |
| HTTP, middleware, routing | Minimal interoperable components; no rewrite for its own sake |
| Container, events, cache, logging | PSR-11/14/6/16/3 where applicable |
| HTTP messages and clients | PSR-7/15/17/18 where applicable |
| Cryptography, OIDC, SAML, sanitization | Native primitives and maintained specialized libraries |
| JSON validation | Maintained parser with duplicate-key detection |
| File storage | Project-owned port; library-backed adapters to evaluate |
| Editor | Tiptap, MIT packages only, built on ProseMirror ([ADR-014](adr/ADR-014-frontends-rendering.md)); the stored format stays the canonical document |
| Telemetry | OpenTelemetry, health and readiness endpoints |

Every significant runtime dependency needs an ADR covering motivation, license, maintenance, CVEs, transitive dependencies, alternatives and replacement strategy. Composer does not imply a general-purpose framework. License: Apache License 2.0 ([ADR-002](adr/ADR-002-license.md)). Independent plugins are not required to use Apache-2.0.

## 5. Persistence and portability

### 5.1 Contracts

PDO is an access interface, not a semantic abstraction over SQL dialects. Repository implementations use explicit SQL. The framework must not become a universal ORM.

```php
interface ContentRepository
{
    public function find(ContentId $id): ?Content;
    public function save(Content $content): void;
    public function search(ContentCriteria $criteria): ContentPage;
}
```

Each module owns its tables and migrations. Access to data owned by others goes through application contracts. Use cases define transaction boundaries, not repositories. Retry is always explicit at the call site ([ADR-004](adr/ADR-004-persistence-transactions-migrations.md)).

### 5.1.1 Identifiers and primary keys

See [ADR-011](adr/ADR-011-identifiers.md).

- **UUID** for entities that need a global or stable identity across export, import and integrations: content, translation groups, users, media, layouts, publicly referenceable revisions. Generated by the application with a maintained library; UUIDv7 proposed. An identifier is never a substitute for authorization.
- PostgreSQL: `uuid`. Future MySQL and MariaDB adapters: `BINARY(16)` in canonical byte order. APIs and exports use the canonical text form.
- **BIGINT** signed identity for internal entities without a global identity. IDs are not assumed to be consecutive.
- The choice is made per entity. Primary and foreign keys use matching types.

### 5.1.2 Ownership, isolation and foreign keys

See [ADR-012](adr/ADR-012-ownership-deletion.md).

There is **one shared database per installation**. Non-core components get the strongest isolation possible. Themes, plugins and custom functions never add columns, triggers or indexes to core tables, and never read or write them directly. Each persistent extension uses its own tables and migrations, with a namespace and an entry in the ownership registry. For example, a plugin for extended user profiles stores profiles in its own tables and references users by UUID.

```mermaid
flowchart LR
  EXT[Plugin / custom functions / theme] --> API[Authorized application contracts]
  API --> CORE[(Core tables)]
  EXT --> PORT[Extension persistence port]
  PORT --> DATA[(Extension-owned tables)]
  API --> EVT[Lifecycle events / outbox]
  EVT --> EXT
  DATA -. Logical core UUID reference .-> CORE
```

- A transaction never spans owners. The core commits its change and writes a lifecycle event to the outbox in the same transaction. Extensions run idempotent cleanup when they receive the event.
- Foreign keys inside one owner are allowed and recommended. Foreign keys from core to extensions are forbidden. Physical cross-owner foreign keys need their own ADR and must never block or cascade a core deletion.
- Deletion, detach, retention and cleanup policies are explicit. A reconciliation job reports orphaned references. An extension cannot block a core deletion.
- Two deployment profiles: **standard** (one database role) and **hardened** (separate roles per owner and a separate migrator role). Both behave the same way because no transaction spans owners.
- Trusted PHP code in the same process is not truly isolated by application rules or database roles. Untrusted code needs process isolation and authorized APIs only.

### 5.2 Capabilities

Drivers declare their actual capabilities from engine, version and configuration. A supported capability does not mean portable syntax.

| Area | Items to verify |
| --- | --- |
| Types | UUID, booleans, JSON, numeric precision, UTC timestamps |
| Queries | upsert, full-text, deterministic pagination, NULL ordering |
| Schema | partial and expression indexes, constraints, introspection |
| Transactions | transactional DDL, savepoints, isolation levels |
| Text | Unicode, collation, case sensitivity |
| Security | database roles, row-level security |

Core features keep equivalent invariants on every supported engine. Optional capabilities can be declared and unavailable. There is no silent degradation of security or consistency.

### 5.3 Schema migrations

A project-owned migrator, PostgreSQL first: registry per owner, version and checksum; migration lock; explicit plan; preflight; journal; final verification. Migrations are immutable after release; fixes are new migrations. Destructive operations are explicit and need a verified backup and a restore procedure. Automatic rollback is not guaranteed.

### 5.4 Backup, restore and portability

Logical export and import stay separate from schema migrations. Before 1.0: verified backup and restore on PostgreSQL. After 1.0, with the MySQL and MariaDB adapters: versioned logical export, module and schema manifest, type mapping, checksums, media references, dependency-ordered import, integrity validation and offline transfer between engines. No live transfer or zero-downtime migration is promised.

### 5.5 File storage

See [ADR-016](adr/ADR-016-file-storage.md). A storage port with local file system and S3-compatible (self-hosted or cloud) adapters. Stored files are never executable. Private files are served through authorized endpoints or short-lived signed URLs.

### 5.6 Background jobs

See [ADR-017](adr/ADR-017-background-jobs.md). A job queue port with a database-backed default adapter. Triggers: system cron (recommended), a WordPress-like pseudo-cron on web requests, or a long-running worker. Delivery is at least once and handlers are idempotent. External brokers such as NATS are post-1.0 adapters.

### 5.7 Data policy

See [ADR-018](adr/ADR-018-data-policy.md). A configurable policy model defines retention and erasure per data category, because the right policy depends on how a deployment uses the system. Modules and extensions declare the personal data they store.

## 6. Content engine

The editorial domain supports declarative content types, typed and validated fields, stable identifiers, slugs and URLs, revisions, drafts, publishing, taxonomies, relations and media. It is **locale-aware from the first migration**: each item has a locale, and translations share a translation group ([ADR-015](adr/ADR-015-i18n.md)). The relational model holds identity, constraints and main relations. Structured JSON payloads are used for extension data where appropriate. Neither indiscriminate EAV nor unconstrained monolithic JSON documents.

The canonical document format is versioned, documented and independent of any editor ([ADR-006](adr/ADR-006-canonical-content-format.md), accepted in part). It is a block-based JSON format with typed attributes and marks; the block and mark catalogues are open points for M1. HTML is a derived representation, with sanitization and contextual escaping. Import, export, round-trip and unknown blocks are handled without silent loss. Content documents, layout documents, design tokens and assets are separate from the start. Search and indexing are adapters.

## 7. Modules, plugins and themes

- **Modules:** official or third-party functional capabilities, installable with declared dependencies.
- **Plugins:** application extensions of one installation, with versioned contracts and explicit extension points.
- **Themes:** presentation, templates, design tokens, assets and configuration; no direct writes to core tables.

```json
{
  "id": "community/newsletter",
  "version": "0.1.0",
  "kind": "plugin",
  "requires": {
    "framework": "^0.1",
    "modules": { "content": "^0.1", "identity": "^0.1" }
  },
  "entrypoint": "Community\\Newsletter\\Plugin",
  "permissions": ["content.read", "users.read"],
  "extensions": ["events.subscribe", "admin.navigation"],
  "personalData": ["newsletter.subscriber.email"]
}
```

Illustrative manifest, not the final format. Manifests are JSON only.

Lifecycle ([ADR-003](adr/ADR-003-module-lifecycle.md)): Discovered, Validated, Rejected, Installed, Enabled, Disabled, Incompatible, Failed, Uninstalled. Enable and disable, and install and uninstall, work in both directions. **An error or an incompatibility in a non-core component never breaks the application.** The kernel quarantines the component, continues without it, and reports the reason in the admin UI and CLI. Purging data is separate, explicit and authorized. A disabled plugin registers no routes, listeners, jobs or shortcodes.

Installation works like WordPress: an administrator can upload and install a plugin or theme package from the admin UI. This is a privileged code deployment with safeguards: a dedicated permission, re-authentication, staging outside the document root, validation without code execution, an atomic swap with automatic restore, an audit log, and a flag that disables UI installation on immutable deployments ([ADR-008](adr/ADR-008-extension-trust-distribution.md)). Composer-based installation is also supported.

PHP plugins and executable templates in the same process are trusted code: the manifest is not a sandbox. Untrusted extensions need isolated processes or services. Events are synchronous and in-process at first. Reliable delivery uses the transactional outbox.

### 7.1 Custom functions

Small local adaptations, similar to WordPress `functions.php`, but independent of the active theme ([ADR-013](adr/ADR-013-custom-functions-shortcodes.md)). Directory `extensions/custom/`, JSON manifest, PSR-4 autoload, explicit entrypoint, registry and typed actions and filters, organized in OOP classes or registered callables. Loading is opt-in and ordered, with collision handling and emergency disabling from the CLI. No PHP execution from CMS fields, shortcodes or the web editor; no `eval`, executable uploads or code changes from a web editor. Custom functions use the same lifecycle as plugins.

### 7.2 Core and custom shortcodes

A shortcode works as in WordPress: an inline snippet in text content, expanded at render time by registered code, like a macro ([ADR-013](adr/ADR-013-custom-functions-shortcodes.md)). Shortcodes live inside the text of content blocks. The source text stays canonical, and expansion happens only at render time. One registry, with names reserved for the core and namespaces for extensions (for example `[cv:gallery id="..."]`, `[custom:notice type="info"]`; syntax to be confirmed by RFC). A deterministic parser with typed attribute schemas and limits on depth, count and size; no arbitrary PHP execution and no uncontrolled recursive regex. OOP handlers registered explicitly, with a rendering context (authorization, locale, preview or publish) and typed output. Unknown or disabled shortcodes are kept as source text. Output is sanitized or escaped HTML, plus a structured representation for headless clients. No direct access to the core database. Tests cover nesting, malicious input, recursion, collisions and cache invalidation.

## 8. API and frontends

Versioned REST API (`/api/v1`). An OpenAPI 3.x document is the contract, with interactive Swagger UI documentation. Pagination, uniform errors, server-side validation, request limits and access control for every resource. No direct exposure of database models. Contract compatibility is checked in CI. Breaking changes need a new version or a documented deprecation.

Native frontends ([ADR-014](adr/ADR-014-frontends-rendering.md)):

- **Studio (administration):** Next.js, React, TypeScript and Tailwind CSS. It is a pure API client. A static export build for PHP-only hosting is a goal, to be validated in M4.
- **Public website:** Next.js with Tailwind CSS, the reference frontend. Node.js is needed only where server rendering is used.
- **Classic PHP renderer:** for theme developers who want a WordPress-like approach. Content stays independent of the theme.

Authenticated draft preview, cache keys that depend on identity and permissions, invalidation after publishing. No secret tokens in frontend bundles.

### 8.1 Swagger / OpenAPI

See [ADR-010](adr/ADR-010-openapi.md). The OpenAPI document is **generated**. Modules own fragments next to their HTTP code. A build step assembles and validates them into `docs/api/openapi.json` (JSON, not YAML; OpenAPI 3.1). That file is committed for review, and CI fails when it is out of date. The machine-readable document is served at `/api/openapi.json` and Swagger UI at `/api/docs` (M2, with access control). Schemas, examples, errors, pagination, security schemes and stable `operationId` values are required. No public route without a documented operation. CI runs conformance tests between the document and the implementation, and detects breaking changes. SDK generation is optional. Admin documentation is protected by configuration. No persistent tokens, no examples with secrets, and no unintended mutating calls in production.

### 8.2 Block editor and Full Site Visual Editor

Before 1.0, Studio provides a **structured block editor** for content: preview, undo and redo, drafts and atomic publishing of revisions. The versioned block document is the canonical source. HTML, CSS and JS are derived artifacts. Blocks expose a schema, an editor, renderers and migrations. Parity between the Next.js and classic renderers is semantic and verified with conformance fixtures. React is never required on public pages.

The **Full Site Visual Editor** (pages, header and footer, templates, sections, reusable components, design tokens, responsive breakpoints, global styles), inspired by WPBakery and Divi for usability, is a **post-1.0 roadmap** item. The data model keeps content, layout, design tokens and assets separate from M1 so that it can be added without a schema redesign.

```mermaid
flowchart LR
  UI[Block editor, later visual editor] --> DOC[Versioned layout and content]
  DOC --> VAL[Validation / authorization]
  VAL --> REV[Draft and published revisions]
  REV --> R[Rendering adapters]
  R --> NEXT[Next.js]
  R --> PHP[Classic PHP]
  R --> CACHE[Versioned render cache / assets]
```

Output quality: semantic and accessible HTML, deduplicated and scoped CSS, design tokens, JS only when needed, no superfluous wrappers or inline styles, deterministic and sanitized output. Site performance: selective pre-rendering and caching per revision, theme, locale and context; invalidation on publish with explicit dependencies; no editor runtime on the public frontend. Performance budgets are set after a reproducible baseline, with fixtures, hardware and browser profiles defined. No claims of better performance than Divi or WPBakery without comparable benchmarks.

## 9. Security and observability

Threat model before identity and plugins (M0): [`THREAT-MODEL.md`](THREAT-MODEL.md). Deny by default, RBAC with object-level authorization, authentication with native primitives and maintained libraries, CSRF protection for cookie sessions, restrictive CORS, rate limiting, session rotation, secure cookies, secrets outside the repository, parameterized queries and allowlists for dynamic SQL identifiers. Uploads with limits, verified MIME types and non-executable storage; HTML sanitization and contextual escaping. Protection against SSRF, path traversal, XSS, SQL injection and supply chain attacks. Logs and audit trails without secrets or unnecessary personal data. Vulnerability policy ([`SECURITY.md`](../SECURITY.md)), SBOM and dependency scanning. Independent review before a stable release.

### 9.1 RBAC and authentication

See [ADR-007](adr/ADR-007-identity-authentication-rbac.md). Native application RBAC: users, roles, atomic permissions and assignments; deny by default; per resource and action checks on the server; authentication separate from authorization. Initial editorial roles (admin, editor, author, reader) confirmed by the maintainer on 2026-12-13, and configurable. Extensions register namespaced permissions and cannot assign them to themselves. Audit of changes, effective revocation and negative tests for every protected operation.

Local authentication with `password_hash` and `password_verify` (Argon2id preferred), single-use expiring reset tokens, revocable sessions and rate limiting. SSO is post-1.0 (maintainer decision, 2026-12-13): M2 delivers local authentication, sessions and RBAC only. When SSO is implemented, it uses OpenID Connect and SAML 2.0 with maintained libraries. Charta Vacua is the relying party or service provider. It verifies issuer, audience, signatures, expiry, nonce and state, and PKCE for OIDC. For SAML it verifies assertion, recipient, correlation and replay, and handles metadata and certificates safely. External identities are linked to stable provider identifiers, never to email alone. Explicit mapping from groups to roles, controlled provisioning and account linking, no implicit escalation, a protected local emergency administrator. Logout, revocation and MFA are defined in ADR-007. Protocols are never implemented by hand.

### 9.2 Multisite and multitenant (roadmap)

The current phase is single-site and single-tenant. Multisite and multitenant are not implemented before a stable 1.0 (maintainer decision, 2026-12-13). Multisite (several sites in one installation) and multitenant (isolation of administrative subjects) are distinct future requirements. Avoid global domain singletons and irreversible assumptions about uniqueness of slugs, configuration, media, cache, jobs, identities and permissions. Prepare application context and ownership boundaries without adding tenant columns everywhere or simulating isolation. Before implementation: ADR-005 on database topology, identifiers, scope, data migration, isolation and cross-tenant tests.

### 9.3 Observability

Health, liveness and readiness endpoints with minimal exposure, structured correlated logs, metrics on latency, errors and queries, optional OpenTelemetry tracing. No mandatory remote telemetry. Performance budgets after a reproducible baseline, not arbitrary numbers.

### 9.4 Native internationalization

See [ADR-015](adr/ADR-015-i18n.md). I18n is a **foundation**, mandatory from M0 for backend, API errors, CLI, Studio, themes and plugins, and from M1 for content.

- Strict UTF-8 JSON catalogs, stable namespaced keys, schema validation and **rejection of duplicate keys** with a maintained parser. No comments, trailing commas or PO files as the native format.
- BCP 47 locales, explicit fallback (for example `it-IT` → `it` → default), configurable default language, safe interpolation and ICU plurals through `ext-intl`.
- No concatenation of translatable fragments; contextual escaping; locale formats; right-to-left support.
- API errors with a stable untranslated code and a localized message.
- Core catalogs cannot be overridden arbitrarily by extensions; authorized overrides are separate.
- CI checks syntax, missing keys, placeholders and plurals.
- Content translation is part of the content model from M1 (locale per item, translation groups). It stays distinct from interface localization. Locale is never a tenant.

Message keys have exactly four segments, `<module>.<component>.<kind>.<id>`. The kind is `info`, `warning`, `error` or `label`. The first segment is the owner module name ([ADR-021](adr/ADR-021-i18n-catalogs.md), revision 2). Error codes are unchanged; their message keys are derived from them.

```json
{
  "content.editor.label.publish": "Publish",
  "content.editor.info.saved": "Content {title} saved.",
  "content.list.label.count": "{count, plural, one {# item} other {# items}}"
}
```

## 10. Preliminary repository layout

```text
charta-vacua/
├── README.md
├── AGENTS.md
├── CONTRIBUTING.md
├── SECURITY.md
├── ROADMAP.md
├── LICENSE
├── NOTICE                     # if applicable
├── composer.json
├── composer.lock
├── bootstrap/
├── config/
├── public/                    # only document root
│   └── index.php
├── bin/
│   └── charta
├── packages/
│   ├── contracts/
│   ├── kernel/
│   ├── http/
│   ├── database/
│   ├── migrations/
│   ├── storage/
│   ├── jobs/
│   ├── extensions/
│   ├── shortcode/
│   └── i18n/
├── modules/
│   ├── identity/
│   ├── authorization/
│   ├── content/
│   ├── taxonomy/
│   ├── media/
│   └── publishing/
├── frontends/
│   ├── studio/                # Next.js admin
│   ├── web/                   # Next.js public frontend
│   └── classic/               # classic PHP renderer
├── extensions/
│   ├── examples/
│   ├── custom/
│   └── themes/
├── locales/
│   └── core/
│       ├── en.json
│       └── it.json
├── tests/
│   ├── unit/
│   ├── integration/
│   ├── contracts/
│   ├── database/
│   ├── security/
│   └── e2e/
├── docs/
│   ├── adr/
│   ├── rfc/
│   ├── archive/
│   └── api/
│       └── openapi.json       # generated
├── deployments/
│   ├── php-fpm/
│   ├── docker/
│   └── kubernetes/
├── compose.yaml               # local verification matrix (podman)
└── containers/                # container images for local verification
```

Monorepo at first; packages separable through Composer and PSR-4 without forcing several repositories. Writable runtime directories (cache, logs, storage) live outside the document root and the code, are configurable and are not versioned. Module locale catalogs live inside each module (`modules/<name>/locales/`).

```text
modules/content/
├── composer.json
├── module.json
├── src/
│   ├── Domain/
│   ├── Application/
│   ├── Contracts/
│   ├── Infrastructure/
│   │   └── Persistence/
│   └── Presentation/
│       └── Http/
├── locales/
├── migrations/
└── tests/
```

Do not create empty folders and classes to anticipate needs that are not proven. The layout is a direction, not an obligation to scaffold everything.

## 11. Development method and agent guardrails

1. Define the problem and the acceptance criteria in an issue.
2. RFC for new contracts or cross-cutting changes; ADR for decisions and trade-offs.
3. Define invariants, interfaces and conformance tests before critical implementations.
4. Implement a minimal vertical slice, with small reviewable pull requests.
5. Run CI, static analysis, tests and scans; update documentation and changelog.
6. Human review for changes to security, schema, public APIs and dependencies.

### KISS, OOP and inline documentation

KISS is binding: no speculative abstractions, deep hierarchies, service locators in the domain or patterns imposed without benefit. Strict OOP: strict types, explicit visibility, typed DTOs and value objects, composition over inheritance, explicit dependency injection, single responsibilities, interfaces at real boundaries. Native PHP functions are allowed; application logic is organized in objects. PHPDoc and inline comments always in English, rigorous and detailed for contracts, classes, methods, non-obvious parameters, exceptions, invariants, side effects, transactions, security and design rationale. No comments that repeat the code; comments change with the code. Technical names and developer diagnostics in English; user texts in i18n catalogs. Documentation is in English by default. PHPStan, a coding standard (PER Coding Style) and documentation review are quality gates.

The binding rules for contributors and agents are in [`AGENTS.md`](../AGENTS.md).

### Quality gates

In this document, **CI** means the verification pipeline. Until hosted CI is introduced (see [`ROADMAP.md`](../ROADMAP.md)), it runs **locally in dedicated podman containers**, and contributors report the commands and results in their pull requests.

CI on PHP 8.5 and 8.6 and PostgreSQL 18 and 19, on real engine instances; PHPUnit unit and integration tests, contract tests shared by adapters, fresh and upgrade migrations, API and authorization tests, backup and restore, lint and PHPStan, secret and vulnerability scanning, license checks and SBOM; validation of the generated OpenAPI document and of JSON catalogs, shortcode tests, ownership isolation, UUIDs, lifecycle fault isolation, RBAC (SSO after 1.0), editor E2E and rendering and accessibility regressions. No merge of unapproved incompatible changes. Coverage is never the only quality indicator.

## 12. Incremental roadmap and Definition of Done

| Milestone | Verifiable deliverable |
| --- | --- |
| M0 Foundation | ADRs needed by M1 accepted (003, 004, 006, 009, 015), threat model, local verification matrix in podman containers, Composer skeleton, kernel bootstrap (configuration, container, registry, lifecycle with fault isolation), i18n catalog loader and validator, OpenAPI generation pipeline, error model, LICENSE, SECURITY and CONTRIBUTING |
| M1 Content slice (local only) | Migrator and database package on PostgreSQL, content module with content types, locale-aware content and translation groups, revisions and drafts, CLI and local API, generated OpenAPI, localized errors |
| M2 Identity and publishing | Local authentication, sessions, RBAC, audit log, publishing workflow with authorized preview; the API becomes exposable |
| M3 Media, taxonomy and jobs | Storage port with local and S3-compatible adapters, media module, taxonomy, job queue with cron and pseudo-cron, outbox, data policy model, reconciliation |
| M4 Frontends | Next.js Studio with the block content editor, Next.js public reference frontend, protected preview, render cache |
| M5 Extensions | Plugin and theme lifecycle with quarantine, admin UI installation, custom functions, core and custom shortcodes, classic PHP renderer and theme, SDK and example extension |
| M6 Hardening | Verified backup, restore and schema recovery, observability, hosting profiles, performance baselines, independent security review, documentation |
| 1.0 | Stable contracts, verified support matrix, tested upgrade and restore, support policy |
| Post-1.0 | MySQL 9.7 LTS and MariaDB 12.3 LTS adapters with cross-engine portability; Full Site Visual Editor; NATS queue adapter; OIDC and SAML SSO; multisite and multitenant (after a stable 1.0); out-of-process untrusted extensions; remote extension catalog. Each needs its own RFC or ADR. See [`ROADMAP.md`](../ROADMAP.md) |

**M0 Foundation is complete (2026-12-13). M1 Content slice is complete (2026-12-15). M2 Identity and publishing is complete (2026-12-18), with the open gap of Swagger UI and the served OpenAPI document (ADR-010), recorded in [`ROADMAP.md`](../ROADMAP.md).**

The M1 slice stays local or not publicly exposed until the M2 security controls exist. The roadmap is not a time estimate. Definition of Done for each milestone: acceptance criteria met, tests verified, documentation updated, decisions approved and no known blocking vulnerability.

## 13. Decisions

The decision records and their status are in [`docs/adr/`](adr/README.md). An ADR is binding only when its status is Accepted or Accepted (partial). Accepted (partial) ADRs list their open points.

## 14. Requirements

The maintainer approved fourteen foundational requirements (R01–R14) in v0.2, as titles. The statements below are derived from the v0.2 text and the maintainer decisions of 13 December 2026. The maintainer confirmed R01–R17 on 13 December 2026. R15–R17 were added on that date. The decisions of that date are: R05 editor is Tiptap ([ADR-014](adr/ADR-014-frontends-rendering.md)); R07 and R12 SSO timing as below; R09 single database and role in the standard profile ([DATABASE-SPECIFICATION §6](DATABASE-SPECIFICATION.md#6-ownership-schema-and-foreign-keys-r09)); R14 key convention ([ADR-021](adr/ADR-021-i18n-catalogs.md), revision 2).

| ID | Requirement | Sections | Expected acceptance evidence |
| --- | --- | --- | --- |
| R01 | Every public HTTP operation is described in a generated, validated OpenAPI document and browsable through Swagger UI. | 8, 8.1, ADR-010 | Generated document up to date in CI, conformance tests |
| R02 | The project supports PHP 8.5+ and PostgreSQL 18+, and declares other versions or engines only after CI verification. MySQL 9.7 LTS and MariaDB 12.3 LTS are post-1.0 targets. | 4, 11, ADR-001 | CI matrix on the declared versions |
| R03 | Local custom functions can extend the system through the extension registry, independently of the active theme, and can be disabled from the CLI. | 7.1, ADR-013 | Installable example, CLI disable test |
| R04 | Core and extension shortcodes are inline text macros, expanded at render time by registered handlers, without arbitrary code execution and without loss of source text. | 7.2, ADR-013 | Registry, parser, security tests |
| R05 | Content is edited in a structured block editor before 1.0. A Full Site Visual Editor follows after 1.0, on a data model that separates content, layout, tokens and assets. | 8.2, ADR-014 | Editing, preview, publish; separated model from M1 |
| R06 | The project is distributed under Apache-2.0. | 4, ADR-002 | LICENSE and SPDX check |
| R07 | Multisite and multitenant are roadmap items, implemented only after a stable 1.0; the current design does not prevent them and does not implement them. | 9.2, 12 | ADR-005 before implementation; no premature implementation |
| R08 | Entities with global identity use UUIDs; internal entities use BIGINT identities; the choice is documented per entity. | 5.1.1, ADR-011 | Contract suite, round-trip tests |
| R09 | Non-core components store data only in their own tables and access core data only through authorized contracts; no transaction spans owners. | 5.1.2, ADR-012 | Ownership, uninstall and deletion tests |
| R10 | Code follows KISS and strict OOP with explicit, typed contracts. | 11 | Static analysis and review |
| R11 | Authorization is native RBAC, deny by default, checked on the server per resource and action. | 9.1, ADR-007 | Authorization matrix and negative tests |
| R12 | Users authenticate locally before 1.0. OIDC and SAML SSO, implemented with maintained libraries, is post-1.0. | 9.1, ADR-007 | Local login, session and revocation tests before 1.0; linking and SSO tests after 1.0 |
| R13 | Code identifiers, PHPDoc and inline comments are in English; documentation is in English by default. | 11 | Review |
| R14 | Interface localization uses strict JSON catalogs with ICU plurals, and content is locale-aware from M1. | 9.4, ADR-015 | Catalog validation, fallback and plural tests, translation group tests |
| R15 | Files are stored through a storage port with local and S3-compatible adapters, never as executable files. | 5.5, ADR-016 | Adapter contract tests, upload security tests |
| R16 | Deferred work runs through a job queue port with cron, pseudo-cron and worker triggers, ready for external brokers. | 5.6, ADR-017 | Idempotency, retry and lock tests |
| R17 | Retention and erasure follow a configurable data policy model that covers core and extension data. | 5.7, ADR-018 | Policy validation, erasure propagation tests |

## 15. Founding principle

Charta Vacua offers a blank page, not a system without rules: freedom of composition on verifiable foundations. Its value lies in editorial contracts, portability, modularity and freedom of presentation, not in the amount of code rewritten.
