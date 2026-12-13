# ADR-023: Database package and migrator (M1)

- **Status:** Accepted
- **Date:** 2026-12-13
- **Requirements:** R02, R08, R09
- **Refines:** [ADR-004](ADR-004-persistence-transactions-migrations.md) open points "migration file format" and "`RetryPolicy` defaults"; [ADR-011](ADR-011-identifiers.md) open point "UUIDv7 and library"

## Context

M1 needs the first persistent slice on PostgreSQL 18 and 19 (Foundation §12). ADR-004 fixes the principles: PDO with explicit SQL, use cases own transactions, explicit retry, a minimal project-owned migrator. The database specification (§3, §8) gives the contracts and the migration procedure. The maintainer decided on 2026-12-13: SQL migration files per engine, and `symfony/uid` for UUIDv7.

## Decision

### 1. Package

- New package `packages/database`, namespace `ChartaVacua\Database`. It holds connections, transactions, capabilities, types and the migrator. It holds no repository: repositories belong to their module (ADR-004).
- PDO stays inside the package. Modules use the `Connection` contract below. Only core modules receive it in M1. Extension connections and roles come with the extension lifecycle (M5, database specification §6).

### 2. Configuration

| Key | Default | Notes |
| --- | --- | --- |
| `database.host`, `database.port`, `database.name` | none, `5432`, none | Required when a module needs the database |
| `database.user`, `database.password` | none | The password should come from the environment (`CHARTA_DATABASE__PASSWORD`), never from a committed file |
| `database.sslmode` | `prefer` | `verify-full` is recommended outside the local profile |
| `database.migration_user`, `database.migration_password` | runtime credentials | Separate migration credentials where the hosting allows (ADR-004) |
| `database.statement_timeout_ms` | `30000` | Applied to each session |

Configuration errors use the existing configuration error path (exit 78, HTTP 503 with a fixed body). Values are never shown.

### 3. Connection

- The connection is opened lazily, at the first query. `/healthz` never touches the database.
- On connect: `PDO::ERRMODE_EXCEPTION`, native prepared statements (`ATTR_EMULATE_PREPARES` false), no stringified fetches, `client_encoding UTF8`, `TimeZone UTC`, `application_name charta`, the statement timeout. A server older than 18 (`server_version_num < 180000`) fails with `database.unsupported_version`.
- Contract:

```php
interface Connection
{
    /** @param array<string, scalar|null|\Stringable> $params named parameters */
    public function execute(string $sql, array $params = []): int;

    /** @return list<array<string, scalar|null>> */
    public function fetchAll(string $sql, array $params = []): array;

    /** @return array<string, scalar|null>|null */
    public function fetchOne(string $sql, array $params = []): ?array;
}
```

  Parameters are always bound by name and by type (`int`, `bool`, `null`, `string`; a `Uuid` binds as its canonical text). SQL text never contains values. Dynamic identifiers come from allowlists and are quoted by `Dialect::quoteIdentifier()`.
- Errors become `DatabaseException` with a `database.*` code and the SQLSTATE in its context. The SQL text and the parameter values are never put in the context or in logs.

### 4. Transactions

- `TransactionManager::run()` and `runWithRetry()` as in ADR-004. Nested `run()` joins the outer transaction. There are no savepoints in M1.
- **`RetryPolicy` defaults:** 3 attempts in total, exponential backoff from 20 ms with full jitter, at most 200 ms between attempts. Retried SQLSTATEs: `40001` and `40P01` only.
- A connection failure during `COMMIT` (SQLSTATE class `08`) throws `database.transaction.outcome_unknown` and is never retried, because the commit may have succeeded.
- `runWithRetry()` inside an active transaction throws `database.transaction.already_active`.

### 5. Identifiers

- **UUIDv7 is confirmed.** `symfony/uid` (MIT, a standalone component, not the framework, GR-002) generates them. On PHP 8.4.1+ it needs no other package (`symfony/uid` 8.2.1 does not pull `symfony/polyfill-uuid`). A small `Uuid` value object in the package wraps it, so that domain code does not depend on the library type.
- PostgreSQL columns use the `uuid` type. APIs use the canonical lowercase text form.

### 6. Migrations

- **Files:** `<module root>/migrations/pgsql/<NNNN>_<name>.sql`. `NNNN` has four digits. Versions start at `0001` and increase by one, with no gaps. `<name>` matches `[a-z0-9_]+`. The engine directory leaves room for the post-1.0 engines.
- **Checksum:** SHA-256 of the file bytes. A changed applied migration fails every migration run with `database.migration.checksum_mismatch` (released migrations are immutable, GR-019).
- **Directives** in leading SQL comments:
  - `-- charta:no-transaction` runs the file outside a transaction. The file must contain one statement (for example `CREATE INDEX CONCURRENTLY`).
  - `-- charta:destructive` needs `--allow-destructive` and `--backup-verified` on the command line (ADR-004).
- **Execution:** every other file runs in one transaction with the journal update, so a file is applied completely or not at all. The file is sent with one `PDO::exec()` call (simple query protocol, several statements allowed). The migrator does not parse SQL.
- **Journal:** table `cv_core_migration` (owner, version, name, checksum, status `started|succeeded|failed`, started and finished times). Primary key (owner, version). The migrator creates it, under the lock, before the first run. A `started` row without `succeeded` (a no-transaction step that was interrupted) blocks further runs until the operator resolves it with `migrate --retry-interrupted`.
- **Lock:** a session-level advisory lock (`pg_try_advisory_lock` on a fixed key). If another migrator holds it, the run stops with `database.migration.locked`.
- **Order:** modules in dependency order (the resolver of ADR-020), then versions ascending.
- **Scope in M1:** core modules only. Extension migrations, ownership grants and uninstall come in M5.
- **CLI:** `bin/charta migrate:status` and `bin/charta migrate [--allow-destructive --backup-verified] [--retry-interrupted]`. Neither command runs on a web request.
- **Readiness:** `/readyz` reports not ready when the database is unreachable or a core migration is pending. The response gives the status only (ADR-022).

## Options considered

| Option | Pros | Cons |
| --- | --- | --- |
| **SQL files per engine (chosen)** | Reviewable; the checksum covers exactly what runs; no code execution to plan | Data migrations need a later ADR revision |
| PHP migration classes | Flexible data transformations | Code runs to build the plan; checksum covers code, not SQL |
| `ramsey/uuid` | Widespread | Bigger API; pulls `brick/math` |
| Own UUIDv7 generator | No dependency | ADR-011 asks for a maintained library |

## Consequences

- One new runtime dependency: `symfony/uid` (MIT).
- The `compose.yaml` test databases are reused. Tests that need a clean schema create a temporary database for each test class and drop it afterwards.

## Security and portability implications

- No SQL in controllers, themes or public extension APIs (database specification). Values are always bound.
- *Portability note:* advisory locks, transactional DDL and `uuid` are PostgreSQL features. They sit behind the migrator and the dialect. MySQL and MariaDB need a different lock and non-transactional DDL handling (post-1.0).
- The migration role may hold DDL rights. The runtime role needs only DML on the tables of its owners (hardened profile, M6).

## Migration and recovery

No schema exists before M1. A failed transactional migration leaves the schema unchanged. An interrupted no-transaction step is marked `started` and must be repeated explicitly. There is no down migration: recovery after a destructive step is a restore (ADR-004).

## Tests

On real PostgreSQL 18 and 19: connection settings and version check; binding of every parameter type; error mapping without SQL or values; commit, rollback and join; retry on `40001` and `40P01` with a forced conflict; no retry inside a transaction; outcome unknown on a broken commit (simulated); fresh install; second run applies nothing; checksum mismatch; version gap; destructive directive without flags; two concurrent migrators; interrupted no-transaction step; `/readyz` with a pending migration.

## Open points

- PHP data migration steps (when the first case needs them).
- Logical export format (ADR-004, M6).

## Implementation notes (M1)

- **Code.** `packages/database` (configuration, `PdoConnection`, `TransactionManager`, `RetryPolicy`, `Uuid`, migrator under `Migration/`). Core commands `migrate` and `migrate:status` are in `packages/core`. `PdoConnection::executeScript()` was added for multi-statement migration files; it is outside the ADR text.
- **Dependency.** `symfony/uid` 8.2.1 (MIT). `symfony/polyfill-uuid` is not installed, because `symfony/uid` 8.2.1 needs only PHP 8.4.1 or later.
- **Connection errors.** `pdo_pgsql` reports a lost connection as SQLSTATE `HY000` (driver code 7). `PdoConnection` maps it to `08006`, so the `outcome_unknown` rule of section 4 applies. This was verified by killing the backend before `COMMIT` on PostgreSQL 18 and 19.
- **Core migrations.** No file exists yet under `charta/core`. The migrator creates `cv_core_migration` itself, under the lock. Ordering is by `MigrationOrder`, which repeats the dependency rule of ADR-020. This duplication is a known debt.
- **Readiness.** `/readyz` checks the database when `database.host` or `database.name` is set, or when a core module ships migration files. `charta/content` ships one (`0001_create_content.sql`), so a database is required now. This is a decision of the implementation. The ADR text does not state it. Its effect is that a database is required even with no database configured, and tests of the composition root use a migrated temporary database.
- **Command behaviour.** `migrate` and `migrate:status` need a configured database; without one they exit with code 78. `migrate` uses `database.migration_user` when set. It runs with `statement_timeout` 0. `migrate:status` exits 0 in every state.
- **Retries.** A `failed` no-transaction row is retried by the next run without a flag. Only a `started` row needs `--retry-interrupted`. A step interrupted midway can leave partial state (for example an invalid index), so the operator checks the schema before the flag is used.
- **Limits.** The migrator does not parse SQL. A `-- charta:no-transaction` file must contain one statement by convention only, and PostgreSQL refuses `CREATE INDEX CONCURRENTLY` inside a multi-statement script. Rows of a module that is not in the run are ignored. A removed file of a listed module gives `database.migration.file_missing`. A cycle in `requires` is rejected by the module loader before `MigrationOrder` sees it.
- **Tests.** `tests/integration/Database/` (`MigratorPg18Test`, `MigratorPg19Test`, `ReadinessPg18Test`, `ReadinessPg19Test`, and the connection, binding and transaction tests), on PostgreSQL 18 and 19.
