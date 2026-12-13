# ADR-004: Persistence, transactions and schema migrations

- **Status:** Accepted (partial)
- **Date:** 2026-12-13
- **Requirements:** R02, R08, R09

## Context

The project uses no general-purpose ORM. Persistence covers three separate problems: data access, schema migrations and logical portability. PostgreSQL 18 is the only engine until 1.0 (ADR-001). The draft `TransactionManager` said that retry must be requested explicitly, but its signature offered no way to request it.

## Decision

### Data access

- PDO with explicit, parameterized SQL. Repositories belong to the owning module. The database package provides connections, transactions, capabilities and types only.
- Dynamic identifiers come from allowlists and are quoted by the dialect.
- PDO is never exposed through public contracts.

### Transactions

Use cases own the transaction boundary. Repositories never commit.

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
     * classified by the driver (serialization failure, deadlock), within the policy limits.
     * The operation must have no external side effects: it can be executed more than once.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     * @throws TransactionAlreadyActive when called inside an active transaction,
     *         because a partial outer transaction cannot be retried.
     */
    public function runWithRetry(callable $operation, RetryPolicy $policy): mixed;
}
```

Savepoints are used only through an explicit, documented contract.

### Schema migrations

- **Proprietary migrator, minimal, PostgreSQL first.** It provides a per-owner registry, a checksum per migration, an exclusive lock, a journal, a preflight and a postcondition check. Released migrations are immutable. Fixes are forward migrations.
- The migrator runs outside the web request path (CLI, or the admin operation under an exclusive lock). It uses migration credentials, which are separate from the runtime credentials where the deployment allows it.
- There is no automatic rollback. Destructive migrations need an explicit flag, a verified backup and a tested restore.

### Logical portability

Logical export and import stay separate from schema migrations. Before 1.0 the scope is backup and restore on PostgreSQL. Cross-engine transfer is on the post-1.0 roadmap with the MySQL and MariaDB adapters.

## Options considered for the migrator

| Option | Pros | Cons |
| --- | --- | --- |
| **Proprietary (chosen)** | Owner-scoped registry and checksums by design; no dependency | Must be built and tested; PostgreSQL first reduces the effort |
| Phinx (MIT) | Mature, supports several engines | No owner registry or checksums; ownership rules need a wrapper |

## Consequences

- One code path for transactions. Retry is always visible at the call site.
- The migrator stays small until the other engines are added.

## Tests

Real PostgreSQL 18 and 19: commit and rollback, join semantics, retry on serialization failure (`40001`) and deadlock (`40P01`), refusal of `runWithRetry` inside an active transaction, migration lock contention, interrupted migration recovery, checksum mismatch.

## Open points

- `RetryPolicy` defaults (attempts, backoff, jitter).
- Logical export format (manifest JSON and NDJSON proposal).
- Migration file format (PHP class or SQL file per step).

## Implementation notes (M1)

The open points "`RetryPolicy` defaults" and "Migration file format" are closed by [ADR-023](ADR-023-database-package-migrator.md) (sections 4 and 6), and their list above is unchanged. The defaults are 3 attempts, a 20 ms base delay, full jitter and a 200 ms cap. The migration file is one SQL file per step, `<module root>/migrations/pgsql/<NNNN>_<name>.sql`. The logical export format is still open.
