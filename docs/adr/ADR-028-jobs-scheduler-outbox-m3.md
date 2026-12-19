# ADR-028: Job queue, scheduler and transactional outbox (M3)

- **Status:** Proposed
- **Date:** 2026-12-19
- **Requirements:** R09, R16, R17
- **Builds on:** [ADR-012](ADR-012-ownership-deletion.md), [ADR-017](ADR-017-background-jobs.md), [ADR-020](ADR-020-kernel-contracts-m0.md), [ADR-023](ADR-023-database-package-migrator.md)
- **Closes (when accepted):** ADR-012 open point "Outbox table schema and delivery guarantees"; ADR-017 open points "Job payload format and versioning" and "Job priority and concurrency limits per job type".

## Context

M3 needs deferred work: media derivatives and reconciliation (ADR-016), scheduled publishing (ADR-027), erasure and retention (ADR-018), email delivery (ADR-025) and cross-owner cleanup (ADR-012). ADR-017 fixed the shape (one queue port, one scheduler, a PostgreSQL queue, three triggers, at-least-once delivery). ADR-012 fixed that a transaction never spans owners and that cross-owner consistency uses a transactional outbox. Neither ADR fixed the tables, the envelope, the claim protocol or the limits. Handlers and events become public contracts for extensions in M5, so they need a decision before code depends on them (GR-005).

One conflict must be resolved explicitly. If the outbox or the queue were one table owned by `charta/jobs`, a module that writes an event in its own transaction would write into a table of another owner. That breaks ADR-012 ("a transaction never spans owners") and the hardened profile (separate runtime roles per owner).

## Options considered

### Outbox placement

| Option | Pros | Cons |
| --- | --- | --- |
| A. One central outbox table owned by `charta/jobs` | One table, simple dispatcher | Every writer crosses owners in its transaction; needs INSERT grants for every role in the hardened profile |
| **B. One outbox table per owner (`cv_<module>_outbox`), read by the dispatcher through registered sources** | Event and change in the same owner transaction; the dispatcher only reads; same pattern as the audit tables (`AuditTable`, `audit.sources`, ADR-026) | One table per emitting module; the dispatcher merges several sources |
| C. Dispatcher marks rows delivered in the owner table | Simple cursor | The dispatcher writes into other owners' tables |

### Outbox read position

| Option | Pros | Cons |
| --- | --- | --- |
| Cursor on the BIGINT identity only | Portable | Skips events: transactions commit out of ID order, so a lower ID can become visible after a higher one was read |
| Per-row `dispatched_at` flag | Portable, exact | Writes into the owner table (option C) |
| **Cursor on `(tx_id, id)` with the PostgreSQL snapshot horizon** | Exact, read-only for the dispatcher | PostgreSQL-specific (`xid8`, `pg_snapshot_xmin`); needs a portability note |

### Queue adapter library

| Option | Pros | Cons |
| --- | --- | --- |
| **Own adapter on the `database` package (`FOR UPDATE SKIP LOCKED`)** | No new dependency; about one table and five statements; ADR-017 already chose the engine | Own code to test (claim, lease, retry) |
| A queue library (for example `symfony/messenger` with its Doctrine transport) | Mature | Pulls Doctrine DBAL; a second persistence layer beside `packages/database` (GR-002, ADR-023) |

### Recurring schedules

| Option | Pros | Cons |
| --- | --- | --- |
| **Fixed intervals in seconds (M3)** | No dependency; enough for M3 needs (outbox dispatch, pruning, reconciliation, scheduled publish polling) | No calendar expressions |
| Cron expressions with `dragonmantank/cron-expression` (MIT) | Familiar | Dependency review, time zone rules; no M3 need |

## Decision

### 1. Package and ownership

- New package `packages/jobs`, namespace `ChartaVacua\Jobs`, module `charta/jobs` (core, always active, depends on `charta/database`). It is kernel infrastructure in the sense of ADR-017, delivered as a core module because it needs the database.
- `charta/jobs` owns `cv_jobs_job`, `cv_jobs_schedule`, `cv_jobs_outbox_cursor`, `cv_jobs_runner` and `cv_jobs_audit`.
- Each module that emits events owns its own outbox table `cv_<module>_outbox`. The table is created by that module's migration, only when the module emits its first event (no speculative tables).
- The outbox writer `OutboxTable` lives in `packages/database`, beside `AuditTable`, so that an emitting module does not depend on `packages/jobs`.

### 2. Job types and registries

| Registry | Key | Entry | Contributed by |
| --- | --- | --- | --- |
| `jobs.types` | `<module>.<name>` (for example `content.publish_due`) | `JobType` | Any active module |
| `jobs.schedules` | `<module>.<name>` | `Schedule` | Any active module |
| `outbox.sources` | `<module>` | `OutboxSource` (table name, owner) | Each emitting module |
| `outbox.subscribers` | `<module>.<name>` | `OutboxSubscription` (event type, job type) | Any active module |

- `JobType` fields: type, handler service ID, supported payload versions with one JSON Schema each, default priority, maximum attempts, concurrency (`unlimited` or `single`), time budget in seconds.
- The type prefix must be the contributing module ID's short name. Collisions are rejected by the registry (ADR-020).
- A disabled, failed or quarantined module contributes nothing (GR-012). The runner claims only jobs whose type is registered. Jobs of an absent type stay `pending`, are never failed by the runner, and are listed by `jobs:list --orphaned`.

Handler contract (sketch, not a stable signature until implemented and reviewed):

```php
interface JobHandler
{
    /**
     * Runs one job. Must be idempotent: the same job can run more than once.
     * Must not keep a database transaction open across a network call.
     *
     * @throws PermanentJobFailure when a retry cannot succeed (no retry)
     * @throws RetryableJobFailure when a later attempt can succeed
     */
    public function handle(JobContext $job): void;
}
```

Any other `Throwable` counts as retryable with the code `jobs.handler.failed`. Its message is not stored; only the class name and a stable error code are stored (no stack trace, no payload values in `last_error`).

### 3. Payload format and versioning

- The payload is a JSON object, at most 64 KiB encoded, decoded with the strict decoder (ADR-019) and validated against the JSON Schema of its version (`opis/json-schema`, already a dependency).
- `payload_version` is a positive integer stored beside the payload. A handler lists the versions it accepts. A job with an unknown version fails permanently with `jobs.payload.unsupported_version`.
- Changing a payload shape adds a new version. A handler keeps accepting the previous version for at least one minor release, so that queued jobs survive an upgrade.
- Payloads carry identifiers and parameters, not data copies: no secrets, no credentials, no personal data except UUIDs (ADR-018). The rule is enforced by review and by a test that rejects payload keys containing `password`, `token`, `secret` or `email` (same rule family as the audit `details`, ADR-026).

### 4. Queue table and claim protocol

`cv_jobs_job` (BIGINT identity primary key: an internal entity, GR-008):

| Column | Notes |
| --- | --- |
| `id` | `bigint generated always as identity` |
| `type`, `payload`, `payload_version` | `text`, `jsonb`, `integer` |
| `priority` | `smallint`, 0 (highest) to 9, default from the job type, default type value 5 |
| `status` | `pending`, `running`, `succeeded`, `failed` (will retry), `dead` (no more attempts) |
| `attempts`, `max_attempts` | Attempts are counted **at claim time**, so a process that crashes inside a handler still uses one attempt |
| `run_at` | Not before this time |
| `lease_until`, `leased_by` | Lease of a running job; `leased_by` is a random runner ID, never a host name |
| `concurrency_key` | Set to the type for `single` types, otherwise null |
| `dedupe_key` | Optional; unique while not null |
| `last_error_code`, `last_error_class` | Safe diagnostics only |
| `created_at`, `started_at`, `finished_at` | `timestamptz` |

- **Claim** (one short transaction, no handler code inside):

```sql
UPDATE cv_jobs_job SET status = 'running', attempts = attempts + 1,
       lease_until = now() + make_interval(secs => :lease), leased_by = :runner, started_at = now()
 WHERE id IN (
       SELECT j.id FROM cv_jobs_job j
        WHERE j.status IN ('pending', 'failed') AND j.run_at <= now()
          AND j.type = ANY(:registered_types)
          AND (j.concurrency_key IS NULL OR NOT EXISTS (
               SELECT 1 FROM cv_jobs_job r
                WHERE r.concurrency_key = j.concurrency_key AND r.status = 'running'))
        ORDER BY j.priority, j.run_at, j.id
        LIMIT :batch
        FOR UPDATE SKIP LOCKED)
RETURNING id, type, payload, payload_version, attempts, max_attempts;
```

- A partial unique index on `concurrency_key WHERE status = 'running'` is the safety net for `single` types. A unique violation (SQLSTATE `23505`) on claim aborts that claim attempt; the runner claims again with `runWithRetry()`-style bounded retries.
- **Run:** each job runs outside the claim transaction. The handler opens its own transactions through `TransactionManager` (ADR-023). Network calls run after commit (ADR-017).
- **Complete:** a conditional update `WHERE id = :id AND leased_by = :runner AND status = 'running'`. If no row matches, the lease was lost and the result is discarded (the job runs again: at-least-once).
- **Lease expiry:** a `running` job whose `lease_until` has passed is reset to `failed` with `jobs.lease.expired` by the runner before each claim, and retried if attempts remain. The lease is the job type's time budget plus 30 seconds.
- **Retry:** exponential backoff from 30 seconds, factor 2, at most 1 hour, full jitter. Default `max_attempts` is 5. After the last attempt the status is `dead`. `dead` jobs stay visible until retention removes them.
- **Deduplication:** `dedupe_key` is unique (partial unique index where not null). Enqueue with an existing key is a no-op that returns the existing job ID. The scheduler and the outbox dispatcher always set a key.

### 5. Enqueue rules and ownership

- `JobQueue::enqueue()` writes into `cv_jobs_job`, a table of `charta/jobs`. A module calls it **outside** its own transactions, or from a job handler of `charta/jobs` origin (the dispatcher).
- A module that needs work to happen **if and only if** its transaction commits writes an outbox event in that transaction, and subscribes a job type to it. The dispatcher turns the event into a job. This is the only transactional path; there is no cross-owner insert into the queue.
- In the standard profile (one runtime role), the public `JobQueue::enqueue()` throws `jobs.enqueue.inside_transaction` when the shared `TransactionManager` reports an active transaction. The dispatcher and the scheduler use an internal enqueue path of `charta/jobs`, inside `charta/jobs` transactions only. In the hardened profile (M6), database grants enforce the rule too.

### 6. Transactional outbox

Outbox table of a module (same DDL template for every owner; the migration is owned by the emitting module):

| Column | Notes |
| --- | --- |
| `id` | `bigint generated always as identity` |
| `tx_id` | `xid8 not null default pg_current_xact_id()` |
| `event_id` | `uuid` (UUIDv7), unique; the stable identity of the event |
| `type`, `version` | `<module>.<entity>.<verb>` in past tense (for example `content.item.deleted`), positive integer |
| `payload` | `jsonb`, identifiers only, at most 16 KiB, same rules as job payloads |
| `occurred_at` | `timestamptz` |

- **Write:** `OutboxTable::record()` inserts one row inside the caller's transaction. The event and the change commit or roll back together.
- **Dispatch:** a scheduled job `jobs.outbox_dispatch` (interval 60 seconds, also enqueued after a commit that recorded an event, as a hint) reads each source in turn:

```sql
SELECT id, tx_id, event_id, type, version, payload, occurred_at
  FROM <source table>
 WHERE (tx_id, id) > (:cursor_tx, :cursor_id)
   AND tx_id < pg_snapshot_xmin(pg_current_snapshot())
 ORDER BY tx_id, id
 LIMIT :batch;
```

  Every transaction with an ID below the snapshot `xmin` has ended, so no row can appear later below the cursor. Rows of rolled-back transactions are never visible. For each event and each matching subscription, the dispatcher enqueues one job with `dedupe_key = 'outbox:<source>:<event_id>:<subscription>'` and the payload `{source, eventId, type, version, payload}`. The jobs and the new cursor in `cv_jobs_outbox_cursor` are written in one `charta/jobs` transaction. The dispatcher only reads the source table.
- **Guarantees:** at-least-once delivery per (event, subscription); no ordering guarantee across sources; order by `(tx_id, id)` within one source is a best effort, not a contract. Subscribers are idempotent and check the current state at time of use (Database specification §8).
- **Stall:** a long open transaction holds back `xmin` and delays dispatch for every source. `idle_in_transaction_session_timeout` is recommended in the hosting profiles (M6). `jobs:status` shows the age of the oldest undispatched event per source.
- **Retention:** each emitting module registers a prune job for its own outbox. It deletes rows older than 7 days **and** below the dispatcher cursor of its source, which it reads through a `charta/jobs` read contract. The owner deletes its own rows; the dispatcher never deletes.

### 7. Scheduler

- A `Schedule` has a key, a job type, a payload, an interval in seconds (minimum 60) and an optional start offset.
- `cv_jobs_schedule` keeps `next_run_at` and `last_enqueued_at` per key. The runner enqueues due schedules with `dedupe_key = 'schedule:<key>:<slot>'`, where the slot is `floor(epoch / interval)`. Two triggers that run at the same time therefore enqueue the job once.
- A schedule whose module is not active is skipped, and its row is kept.

### 8. Triggers and runner

| Trigger | Command or hook | Limits (defaults) |
| --- | --- | --- |
| System cron (recommended) | `bin/charta jobs:run [--limit=n] [--time-budget=s]` | 100 jobs, 50 seconds |
| Pseudo-cron | After the HTTP response, only when `fastcgi_finish_request()` exists | Enabled by `jobs.pseudo_cron.enabled` (default `true`), at most once per `jobs.pseudo_cron.min_interval_seconds` (60), 5 jobs, 2 seconds; skipped when a cron or worker run was recorded in the last 5 minutes |
| Worker | `bin/charta jobs:work [--max-jobs=n] [--max-memory=MiB]` | Exits after 1,000 jobs or 128 MiB, for the supervisor to restart; idle poll 1 to 5 seconds with backoff |

- One run holds a session-level advisory lock per trigger kind only for pseudo-cron (one pseudo-cron run at a time). Cron and workers run concurrently; `SKIP LOCKED` separates them.
- The worker calls `Container::resetRequestScope()` (ADR-020) after each job, and never reuses a transaction across jobs (Kernel specification K08).
- Each run updates `cv_jobs_runner` (trigger kind, last start, last finish, jobs run). This is the "time of the last run" that ADR-017 asks the admin UI to show.
- A handler exception never stops the runner. An uncatchable failure (fatal error, time limit) ends the process; the lease expires and the attempt is already counted (section 4).

### 9. Configuration

| Key | Default | Notes |
| --- | --- | --- |
| `jobs.pseudo_cron.enabled` | `true` | WordPress-like reach on shared hosting (ADR-017); production profiles should disable it and use cron |
| `jobs.pseudo_cron.min_interval_seconds` | `60` | 10 to 3600 |
| `jobs.pseudo_cron.time_budget_ms` | `2000` | 100 to 10000 |
| `jobs.retention.succeeded_days` | `7` | Pruned by `jobs.prune` |
| `jobs.retention.dead_days` | `30` | Pruned by `jobs.prune` |

### 10. CLI, audit and errors

- CLI (operator principal, ADR-026): `jobs:run`, `jobs:work`, `jobs:status`, `jobs:list [--status=s] [--type=t] [--orphaned]`, `jobs:show <id>`, `jobs:retry <id>`, `jobs:cancel <id>` (pending or failed only).
- `jobs:retry` and `jobs:cancel` write `cv_jobs_audit` rows through `AuditTable` (`jobs.job.retry`, `jobs.job.cancel`), and the table is registered in `audit.sources`.
- No HTTP API in M3. A read-only jobs API for Studio (M4) needs OpenAPI fragments and the permissions `jobs.job.read` and `jobs.job.manage` (open point).
- Error codes start with `jobs.` and have English and Italian messages (ADR-021).

## Consequences

- Every emitting module adds one outbox table and one prune schedule. This is the price of keeping transactions inside one owner.
- Cross-owner work has a delay: at least one dispatcher cycle plus one runner cycle. With cron every minute, the typical delay is one to two minutes; with pseudo-cron only, it depends on traffic.
- Handlers must be idempotent and state-checking. A handler that is not idempotent is a defect, not a configuration problem.
- The queue and the outbox add write load to the shared database. Pruning bounds the table size.

## Security and portability implications

- **Threat model:** new entries for TB "job runner" (handler runs with the operator-level trust of in-process code; payloads are data, never class names; the handler is resolved only from the `jobs.types` registry, no class dispatch from payloads, GR-011) and for queue flooding (deduplication, priority, per-type `single` concurrency). D1 of the M3 plan updates the threat model before implementation.
- **No secrets in payloads** (section 3). Email delivery jobs carry a user UUID and a template key; the address is read at run time.
- **PostgreSQL-specific constructs:** `FOR UPDATE SKIP LOCKED` (also in MySQL 8+ and MariaDB 10.6+), `xid8`, `pg_current_xact_id()`, `pg_snapshot_xmin()` and `jsonb`. The outbox horizon carries a core invariant (no skipped events), so it has this portability note: a post-1.0 MySQL or MariaDB adapter needs another exact read position (for example per-row dispatch state owned by the emitting module, through an `OutboxSource` method). The `OutboxSource` contract therefore exposes "read after cursor" and not SQL, so that the change stays inside adapters.
- **External brokers (NATS, post-1.0):** the `JobQueue` and `JobHandler` contracts carry no SQL and no row IDs in their public signatures beyond an opaque job ID, so a broker adapter can replace the database queue without handler changes (ADR-017).

## Migration and recovery

- New tables only; no existing table changes. `charta/jobs` migrations `0001_jobs` (job, schedule, runner, cursor) and `0002_audit`.
- The first outbox tables (`cv_content_outbox`, later `cv_identity_outbox`) come with the first feature that emits an event, as forward migrations of their module.
- Recovery: `dead` jobs are retried with `jobs:retry`. A lost dispatcher cursor can be reset to `(0, 0)`: deduplication keys make the replay harmless for events still in the outbox.
- `identity:prune` (current `PruneCommand`) becomes a scheduled job `identity.prune`. The CLI command stays for manual use.

## Tests

PostgreSQL 18 and 19 integration suites (real engine, no mocks for claim or horizon):

- Claim: two concurrent runners never claim the same job; `single` types never run twice at once; priority and `run_at` order.
- Crash and lease: a killed handler process leaves the job claimable after the lease, with the attempt counted; `dead` after `max_attempts`.
- Retry: backoff bounds; permanent failure stops retries; unknown payload version fails permanently.
- Outbox: event and change roll back together; a transaction that commits after a later one is still dispatched (two connections, out-of-order commit); replay after cursor reset enqueues no duplicates; dispatcher holds no write on source tables (checked with a read-only role in the test).
- Ownership: the public `enqueue()` inside an active transaction throws `jobs.enqueue.inside_transaction`.
- Registry: a quarantined module's jobs are not claimed and are listed as orphaned; its schedules do not fire.
- Scheduler: two simultaneous triggers enqueue one job per slot.
- Worker: request-scoped state does not leak between jobs (K08).
- Pseudo-cron: skipped without `fastcgi_finish_request()`, bounded by budget, lock prevents overlap.
- i18n: every `jobs.*` error code has `en` and `it` messages.

## Open points

- HTTP read API and permissions for Studio (M4).
- Cron expressions instead of intervals (needs a dependency review).
- Default value of `jobs.pseudo_cron.enabled` per hosting profile (ADR-009, M6).
- Per-type concurrency limits above 1 (no M3 need).
- Event catalogue: each module documents its events, versions and payload schemas in its own ADR or implementation notes.

## Maintainer approval

Pending.
