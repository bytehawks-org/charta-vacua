# Charta Vacua — Database Specification v0.2

**Status:** technical proposal derived from Foundation v0.3 — 13 December 2026
**License:** Apache-2.0
**References:** [Foundation v0.3](CHARTA-VACUA-FOUNDATION-v0.3.md), [Kernel](KERNEL-SPECIFICATION.md), [ADRs](adr/README.md). In particular R02, R07–R09, R14, R17.
**Supersedes:** v0.1 (Italian original kept in [`archive/`](archive/DATABASE-SPECIFICATION-v0.1.it.md))

The Foundation and the accepted ADRs are binding. New details (export format, naming, outbox and lock mechanisms) are proposals that need an ADR. This is not a final SQL schema and not a claim of verified compatibility.

## 1. Goals and baseline

See [ADR-001](adr/ADR-001-runtime-baselines.md). PHP 8.5+ and PDO. **PostgreSQL 18+ is the only supported engine until 1.0**; CI runs on PostgreSQL 18 and 19. MySQL 9.7 LTS and MariaDB 12.3 LTS are post-1.0 targets. Before then, the design stays portable to them, but no adapter, CI job or support claim exists. Releases without security support are not recommended in production.

No general-purpose ORM. Explicit parameterized SQL, repositories per domain, thin adapters. Persistence covers three separate problems: data access, schema migration, and backup and portability. No live transfer.

### 1.1 Portability discipline before 1.0

PostgreSQL features are allowed when they sit behind an adapter and a declared capability. The domain and application layers stay engine-neutral. A new PostgreSQL-specific construct that carries a **core invariant** (for example a partial unique index or an exclusion constraint) needs a note in the owning module. The note says how MySQL 9.7 and MariaDB 12.3 would enforce the same invariant. If no equivalent exists, the invariant is enforced in the application layer as well.

## 2. Architecture and responsibilities

```mermaid
flowchart TD
  U[Application use case] --> R[Domain repository contract]
  U --> T[Transaction manager port]
  A[Repository implementation] -. implements .-> R
  A --> D[Driver and dialect]
  T --> C[Connection provider]
  D --> C
  C --> P[PDO]
  P --> PG[(PostgreSQL)]
```

The domain knows no driver, DSN, query builder or PDO. The use case owns the transaction boundary; repositories never commit. Common implementations for CRUD; specializations only where semantics or performance require them. No attempt to create a universal SQL language. Adapters normalize classifiable errors without exposing SQL or credentials in user messages.

```text
packages/database/src/
  Contracts/
  Connection/
  Transactions/
  Capabilities/
  Types/
  Drivers/
    PostgreSQL/
packages/migrations/src/
modules/content/
  src/Infrastructure/Persistence/
  migrations/
tests/database/
```

Do not create empty directories or useless wrappers. The database package contains no editorial repositories; they belong to the modules. Drivers for other engines and the portability package are added with their post-1.0 milestone.

## 3. Preliminary contracts

See [ADR-004](adr/ADR-004-persistence-transactions-migrations.md).

```php
<?php
declare(strict_types=1);

/** Runs an application operation inside one database transaction. */
interface TransactionManager
{
    /**
     * Runs the operation once. Commits on success, rolls back on any throwable.
     * When a transaction is already active, the operation joins it: no inner commit.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function run(callable $operation): mixed;

    /**
     * Runs the operation in a new transaction and repeats it on transient failures
     * classified by the driver, within the policy limits.
     * The operation must have no external side effects.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     * @throws TransactionAlreadyActive when called inside an active transaction.
     */
    public function runWithRetry(callable $operation, RetryPolicy $policy): mixed;
}

/** Describes verified capabilities for the active database configuration. */
interface DatabaseCapabilities
{
    public function supports(DatabaseFeature $feature): bool;
}
```

Transient failures on PostgreSQL are SQLSTATE `40001` (serialization failure) and `40P01` (deadlock detected). Ambiguous commits, for example a connection lost during `COMMIT`, are never retried automatically.

`DatabaseFeature` is a proposed enum, with one case per operation and no ambiguous generic flags. Connections are private to adapters. Connection, charset (`UTF8`), time zone (`UTC`), configuration and capabilities are tested; incompatible configuration fails fast. PDO is never exposed through public plugin contracts. Values are parameterized; dynamic identifiers come only from allowlists and are quoted by the dialect. Exception error mode; native prepared statements where supported and verified. No logging of queries with sensitive parameters.

## 4. Types, identifiers and invariants (R08)

| Concept | PostgreSQL (supported) | MySQL 9.7 (post-1.0) | MariaDB 12.3 (post-1.0) | Logical contract |
| --- | --- | --- | --- | --- |
| UUID | `uuid` | `BINARY(16)` | `BINARY(16)` | canonical UUID string |
| Technical ID | `BIGINT GENERATED ... AS IDENTITY` | `BIGINT AUTO_INCREMENT` | `BIGINT AUTO_INCREMENT` | signed 64-bit integer |
| JSON | `jsonb` | `JSON` | `JSON` (alias of `LONGTEXT` with validity check) | validated structured document |
| Boolean | `boolean` | compatible type + constraint | compatible type + constraint | true/false |
| Time | `timestamptz` | `DATETIME(6)` UTC | `DATETIME(6)` UTC | UTC instant |
| Decimal | `numeric(p,s)` | `decimal(p,s)` | `decimal(p,s)` | exact decimal string |
| Text | UTF-8 | `utf8mb4` | `utf8mb4` | Unicode |

The future-engine columns are indicative and will be tested in their milestone. Define temporal precision, range, ordering, nulls, Unicode normalization, comparison semantics and explicit collations where relevant. Do not rely on implicit coercion for invariants. JSON is also validated in the application, including duplicate keys: `jsonb` keeps only the last duplicate key without an error. BIGINTs are exposed to JS clients as decimal strings where precision could be lost. No floating point for exact decimals.

UUIDs ([ADR-011](adr/ADR-011-identifiers.md)) for entities with a stable, portable identity: content, translation group, user, media, layout, referenceable revision. UUIDv7 proposed, generated by the application with a maintained library. The PostgreSQL 18 `uuidv7()` function is not used as the source of identifiers, so that future engines behave the same way. On MySQL and MariaDB the binary mapping uses canonical byte order without swaps. MariaDB's native `UUID` type is not used, because it reorders bytes for some UUID versions. UUIDs are not secrets or authorizations. BIGINT signed for internal registries and associations that need no global identity; composite keys when they represent a natural constraint. No assumption of consecutive numbers. Round-trip, ordering, collision, conversion and import tests.

## 5. Capabilities and engine differences

| Capability | Strategy |
| --- | --- |
| Partial and expression indexes | Engine-specific optimization; core invariants keep an alternative schema or transactional enforcement (section 1.1) |
| Full-text search | Separate adapter; results and ranking not necessarily identical; minimum semantics documented |
| JSON and indexing | Engine-specific paths and indexes; common canonical validation |
| Upsert | SQL per dialect; same uniqueness and concurrency conditions |
| Transactional DDL | Detected per operation; explicit recovery where unavailable |
| RLS | Optional, not a prerequisite of the single-tenant phase; application policies always present |
| Savepoints and isolation | Explicit contracts, concurrency and deadlock tests |
| Pagination | Deterministic ordering, unique tie-breaker, explicit null ordering |

Capabilities come from version and configuration and are verified in tests, not derived from the engine name alone. No silent fallback that reduces security or integrity. Native optimizations are allowed if they keep the public invariants. Indexes follow real queries and `EXPLAIN`. Benchmarks use reproducible datasets.

## 6. Ownership, schema and foreign keys (R09)

See [ADR-012](adr/ADR-012-ownership-deletion.md).

**One shared database per installation.** Every table has one registered owner: the core, an official module or an extension. Naming: `cv_<module>_<entity>` for the core and modules. Extensions use a dedicated prefix derived from their namespaced ID, with deterministic identifiers, collision checks and compatible lengths. PostgreSQL limits identifiers to 63 bytes. No PostgreSQL schemas per owner by default, to keep future engines portable. The migrator, not the plugin, controls the ownership registry.

Maintainer decision (R09, 2026-12-13): the standard profile uses one database and one runtime role. Each component or plugin has its own prefixed tables, as independent of core tables as possible. Hardened per-extension roles, described below, stay optional.

Non-core components get the strongest isolation possible. For example, a plugin for extended user profiles creates `ext_<vendor>_<name>_profile`, references users by UUID, and reads users only through the identity module's contract.

```mermaid
flowchart LR
  X[Extension] --> API[Authorized application service]
  API --> CR[Core repository]
  CR --> C[(Core-owned tables)]
  X --> ER[Extension persistence port]
  ER --> E[(Extension-owned tables)]
  E -. logical UUID reference .-> C
  API --> O[Transactional outbox]
  O --> X
```

Rules:

- No direct access to core tables from public extension contracts.
- No `ALTER`, `DROP`, trigger, index or grant on core tables from plugins.
- Foreign keys inside one owner are allowed and preferred.
- No foreign keys from core tables to extensions.
- Extension-to-core references are logical by default (stable UUID, validated through an application service).
- A physical cross-owner foreign key is an exception that needs its own ADR. The core creates and manages it, with an explicit detach and deletion plan. `NO ACTION` and `RESTRICT` are not assumed harmless. No uncontrolled cascade, and no veto on core deletion.
- Official modules also declare dependencies and ownership. Foreign keys between core modules need a lifecycle contract and an explicit policy.
- **A transaction never spans owners.**

| Credential class | Privileges | Profile |
| --- | --- | --- |
| Runtime (single role) | DML on all application tables, no DDL | Standard |
| Core runtime | DML on core-owned tables, no DDL | Hardened |
| Extension runtime | DML on its own tables only | Hardened |
| Migrator | Authorized DDL; not reachable from public requests | Both |
| Read-only diagnostics | Strictly needed reads, no sensitive payloads | Both |

In the hardened profile, each extension uses its own connection with its own role. This works because no transaction spans owners. Negative tests run on real privileges. An in-process trusted PHP plugin can still reach any resource of the process, so strong isolation is not promised. Untrusted code runs out of process, through authorized APIs, without the core DSN. Shared hosting with a single role is the standard profile and is declared as reduced protection.

## 7. Deletion, concurrency and consistency

```mermaid
sequenceDiagram
  participant U as Authorized use case
  participant D as Core transaction
  participant O as Outbox
  participant J as Job runner
  participant E as Extension handler
  U->>D: Validate policy and lock/version check
  D->>D: Remove, tombstone or pseudonymize core entity
  D->>O: Persist lifecycle event in the same transaction
  D-->>U: Commit
  J->>O: Claim pending events (SKIP LOCKED)
  J->>E: Deliver (at least once, retryable)
  E->>E: Idempotent detach, anonymize or purge per data policy
```

Each entity defines hard delete, soft delete (tombstone), retention and privacy erasure, and the rules for media and revisions, according to the data policy model ([ADR-018](adr/ADR-018-data-policy.md)). A tombstone is not a final deletion. Critical core operations run in one core transaction. Extension cleanup always goes through the outbox. The event is recorded atomically with the change. Delivery is at least once, through the job runner ([ADR-017](adr/ADR-017-background-jobs.md)), with deduplication, bounded retries, observable error state, recovery and reconciliation. No network calls inside a database transaction. Logical references do not guarantee physical integrity. Creation-time validation, handling of create and delete races, state checks at time of use, cleanup and reconciliation are mandatory. An extension cannot block a core deletion indefinitely.

**Immutable revisions and erasure:** a revision references its author by UUID. Erasure pseudonymizes the person behind the UUID and does not rewrite revisions.

Concurrency: optimistic locking with a version column for content and layouts, transactions and targeted locks for invariants. Tests cover two concurrent updates, delete and update, duplicate slugs, rollback, deadlock, lost connection and ambiguous commit. Automatic retry only through `runWithRetry`, for operations without external side effects. Nested `run()` joins the outer transaction; savepoints only through an explicit, documented contract; no inner commit. The isolation level is declared per use case and tested.

## 8. Schema migrations

A project-owned migrator, PostgreSQL first. Migrations per owner and version, deterministic ordering by dependencies, a checksum that is immutable after release, a registry of outcomes, and an exclusive lock. On PostgreSQL the lock is a session-level advisory lock, with semantics verified in tests. The migration runner is separate from the web runtime. Admin UI operations call it under the administrative lock (ADR-008). The plan includes prerequisites, destructive operations, postconditions, recovery and application version compatibility.

```text
preflight -> acquire lock -> recheck plan -> verify backup if required
-> journal start -> execute steps -> verify schema/data -> record success -> release lock
```

PostgreSQL has transactional DDL, except for some statements such as `CREATE INDEX CONCURRENTLY`. Such steps are journaled individually so that an interruption is detected and the step can be repeated. Atomic DDL is not the same as rolling back a sequence of DDL. Automatic rollback is not promised. A destructive migration needs approval, a verified backup and a tested restore. Released migrations are never changed; fixes go forward. An application upgrade checks schema compatibility; readiness is negative on an incompatible schema. Tests: clean install, upgrade from supported versions, interruption midway, checksum mismatch, two concurrent migrators, recovery, extension uninstall.

## 9. Backup, restore and logical portability

**Before 1.0:** verified backup and restore of a PostgreSQL installation (database and storage, ADR-016), on the same and the next major PostgreSQL version.

**After 1.0**, with the MySQL and MariaDB adapters, logical portability between engines. The design below is the current proposal.

Offline transfer: writes suspended (including workers and jobs), source preserved, new destination. SQL dumps are never copied between engines. Proposed format: versioned JSON manifest, typed NDJSON records, checksums and a media inventory, with a strict schema and limits. Consistent export from a snapshot or a verified quiescent state.

```text
export/
  manifest.json
  data/<owner>/<entity>.ndjson
  assets/manifest.json
  checksums.sha256
```

The manifest holds format, application and schema versions, modules and versions, source engine, timestamp, cardinalities, dependencies, logical types, assets and checksums. By default the package contains no DSN secrets, sessions or tokens. Personal data and password hashes are sensitive material: encryption and access control depend on the export profile and on the data policy (ADR-018). A full backup is distinct from a content transfer. Archive paths are validated, size is limited, and exported content is never executed.

1. Preflight: inventory, versions and target compatibility; check extensions and capabilities.
2. Suspend writes and create a consistent export, with checksums and counts.
3. Initialize the destination with the migrator, without reusing existing data.
4. Import in dependency order, in controlled batches; keep UUIDs and technical IDs or remap them with a complete registry.
5. Realign sequences and auto-increments; validate foreign keys, uniqueness, logical references, cardinalities, semantic checksums, assets and functional queries.
6. Verify the application on the destination; cut over only after approval; keep the source until confirmation and a rollback plan.

Constraints are never disabled indiscriminately. An interrupted import leaves a non-public destination and restarts from a verified checkpoint or from scratch. No silent loss of types, precision, metadata or unknown blocks. Incompatible plugins block the preflight or need an explicit, documented exclusion; they are never dropped automatically.

## 10. Preliminary editorial model (not DDL)

```mermaid
erDiagram
  CONTENT_TYPE ||--o{ CONTENT : classifies
  TRANSLATION_GROUP ||--|{ CONTENT : groups
  CONTENT ||--o{ REVISION : owns
  CONTENT ||--o{ CONTENT_TERM : tagged
  TERM ||--o{ CONTENT_TERM : associates
  CONTENT ||--o{ CONTENT_MEDIA : references
  MEDIA ||--o{ CONTENT_MEDIA : associates
```

Conceptual relations; ownership and physical foreign keys come from ADRs. Core entities have identity, state and timestamps. Revisions are immutable, and the published revision reference stays consistent with the content.

**Locale-aware from the first migration** ([ADR-015](adr/ADR-015-i18n.md)): each content item has a BCP 47 locale and belongs to a translation group (UUID). Slugs are unique per content type and locale, in the relevant scope. Fallback for missing translations is explicit configuration, never silent for published content.

Relational metadata plus structured JSON payloads for versioned documents; neither indiscriminate EAV nor monolithic JSON. Content documents, layout documents, design tokens and assets are distinct from M1, so that the post-1.0 Full Site Visual Editor needs no schema redesign. Explicit associations for media and taxonomies. Indexes for lookups, slugs in their scope, editorial queries and needed foreign keys. No `tenant_id` everywhere without an approved isolation model: single-site now. Future evolution is assessed for keys, uniqueness, context and export, with no promise of automatic conversion.

## 11. CI matrix and acceptance

| Suite | PostgreSQL 18 | PostgreSQL 19 |
| --- | --- | --- |
| Repository contract | required | required |
| Schema fresh, upgrade and recovery | required | required |
| Types and UUID round-trip | required | required |
| Transactions, retry and concurrency | required | required |
| Ownership and grants (both profiles) | required | required |
| Delete, uninstall, outbox and reconciliation | required | required |
| Backup and restore | required | required |

CI runs on real instances with exact versions recorded; SQLite is never a substitute. A version is declared supported only after the tests pass. The MySQL 9.7 and MariaDB 12.3 columns, and the six cross-engine portability directions (PG→MY, PG→MA, MY→PG, MY→MA, MA→PG, MA→MY), are added in the post-1.0 milestone. Fixtures cover Unicode, nulls, precision, UUIDs, BIGINTs, JSON, content in several locales, revisions, media, extensions, constraints and invalid cases.

| ID | Acceptance criterion |
| --- | --- |
| D01 | Same repository invariants on every declared engine and version |
| D02 | UUIDs and BIGINTs preserved or remapped without loss or collisions |
| D03 | A plugin cannot change the core schema through the API or the migrator; grants tested in the hardened profile |
| D04 | Core deletion and uninstall do not compromise other owners; outbox cleanup verified |
| D05 | Recovery after an interrupted migration verified |
| D06 | Backup and restore with verified integrity (cross-engine directions after 1.0) |
| D07 | SQL injection, error leakage and secrets in logs excluded by negative tests |
| D08 | Transactions, retries and side effects respect concurrent invariants |
| D09 | Reproducible query benchmarks with recorded datasets and versions |
| D10 | Locale-aware content: slug uniqueness per locale, translation groups, explicit fallback |

## 12. Open decisions and deliverables

ADR-004: `RetryPolicy` defaults, migration file format, export format. ADR-011: UUIDv7 confirmation and per-entity mapping. ADR-012: extension prefix format, outbox schema. ADR-018: policy configuration format. ADR-005: future isolation (post-1.0). ADR-006: document schema. First slice (M1): PostgreSQL connection, transaction manager, migrator, one locale-aware content repository, initial migration, real-engine tests. No universal query builder in advance. This specification includes no executable DDL and no proof of compatibility.

**First slice status (M1, 2026-12-13).** Implemented: PostgreSQL connection (`packages/database`, [ADR-023](adr/ADR-023-database-package-migrator.md)), the transaction manager with `run` and `runWithRetry`, `Uuid` (UUIDv7), the migrator with journal, lock and checksums, and the `migrate` and `migrate:status` commands. The content repository is in `packages/content` ([ADR-024](adr/ADR-024-content-module-m1.md)), with migration `0001_create_content.sql`. Tests run on PostgreSQL 18 and 19 in the local podman matrix. Not implemented: MySQL and MariaDB adapters, backup, restore, logical export and import, and ownership grants. The "no executable DDL" sentence above describes the M0 spec only. The first executable migration is the one of `charta/content`.

**M2 status (2026-12-18).** Implemented: identity migrations `0001_users` to `0006_audit` (roles and audit included), content migration `0002_publishing_audit.sql` (publishing columns, a composite foreign key from the published revision to its item, `cv_content_audit`). Each owner writes its audit table in the same transaction as its change, through `AuditTable` in `packages/database`; the merged reader uses the registry `audit.sources`. Audit tables have a common schema and no trigger. The runtime role has no UPDATE or DELETE grant on them only in the hardened profile (M6), so that is not enforced yet. Tests run on PostgreSQL 18 and 19 in the local podman matrix.

**Migration file rules (ADR-023 section 6).** Files are `<module root>/migrations/pgsql/<NNNN>_<name>.sql`, with four-digit versions from `0001`, no gaps and names `[a-z0-9_]+`. A released file is immutable: the migrator stores its SHA-256 and fails on a change. Directives in leading comments: `-- charta:no-transaction` and `-- charta:destructive`. Other files run in one transaction with their journal row.
