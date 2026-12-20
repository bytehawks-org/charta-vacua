# ADR-028: Jobs, scheduler and outbox (M3)

- **Status:** Proposed
- **Date:** 2026-12-18
- **Requirements:** R09, R16
- **Builds on:** [ADR-012](ADR-012-ownership-deletion.md), [ADR-017](ADR-017-background-jobs.md), [ADR-023](ADR-023-database-package-migrator.md), [ADR-026](ADR-026-rbac-audit-m2.md)

## Context

ADR-017 decides a database-backed job queue, three triggers (system cron, pseudo-cron, long-running worker), at-least-once delivery and no network call inside a transaction. It leaves open the payload format, priority and concurrency. ADR-012 decides that cross-owner consistency goes through a transactional outbox, and leaves open its schema and delivery guarantees. M3 needs both: media files are deleted after commit, taxonomy assignments are cleaned when content is deleted, and retention runs on a schedule (ADR-031).

The rule that shapes this ADR is ADR-012: **a transaction never spans owners**. The job table belongs to `charta/core`. A module therefore cannot insert a job in the same transaction as its own data.

## Decision

### 1. Jobs

- One job table `cv_core_job`, owned by `charta/core`. The primary key is a `BIGINT` identity: jobs are internal entities (ADR-011).
- Columns: `type`, `payload` (JSON), `priority` (smallint, higher first), `status`, `attempts`, `max_attempts`, `run_after`, `lease_until`, `worker`, `dedupe_key` (unique, nullable), `last_error_code`, `created_at`, `finished_at`.
- Status values: `queued`, `running`, `succeeded`, `failed` (retry pending) and `dead` (attempts exhausted or a permanent failure). A `dead` job stays visible until retention removes it (ADR-031).
- **Payload:** a JSON object with a version field `v` (integer). The maximum size is 64 KiB. A payload holds identifiers and parameters, never secrets, and personal data only when the job needs it. A handler rejects a version it does not know as a permanent failure.
- **Job types** are registered in a registry `jobs.handlers`. A type key has the form `<module>.<name>`, and its first segment must be the module segment of the owner, as for permissions (ADR-026). The definition holds: the handler service ID, `maxAttempts` (default 5), `timeoutSeconds` (default 60), `concurrency` (default 1, the maximum number of running jobs of the type) and the backoff (exponential from 30 s, capped at 1 h, with jitter).
- **Claim.** A worker claims jobs with `SELECT ... FOR UPDATE SKIP LOCKED` in a short transaction. The claim sets `running`, `attempts + 1`, `worker` and `lease_until = now + timeout`. The handler then runs **outside** that transaction. A job whose lease has expired is claimable again, so a crashed worker loses no job. The claim skips a type that already runs `concurrency` jobs.
- **Result.** Success sets `succeeded`. A `RetryableJobFailure` or any other exception sets `failed` with `run_after` = now + backoff, or `dead` at the last attempt. A `PermanentJobFailure` sets `dead` at once. Only the stable error code is stored, never an exception message.
- **Inactive types.** A job whose type has no active handler (disabled or failed module) stays `queued` and is not claimed. It does not fail. `jobs:list` shows it.
- **Enqueue.** `JobQueue::enqueue(type, payload, options)` runs in its own core transaction. Code that needs a job *atomically with its own data* writes an outbox event instead (section 3). A `dedupe_key` makes an enqueue idempotent: a second enqueue with the same key is a no-op while the first job exists.

### 2. Scheduler

- Schedules are registered in a registry `jobs.schedules`: key, job type, payload, and an **interval in seconds** (minimum 60). There are no cron expressions in M3.
- Each schedule has a row in `cv_core_schedule` with `last_slot`. The slot of a run is `floor(unix time / interval)`. The scheduler enqueues the job only through a conditional `UPDATE ... SET last_slot = :slot WHERE key = :key AND last_slot < :slot`. Only one of several concurrent triggers wins, without an advisory lock, and the statement is portable.
- A missed slot is not replayed: after downtime the schedule runs once, then continues.
- **Triggers** (ADR-017):
  - `bin/charta jobs:run [--max-jobs=n] [--max-seconds=s]`: runs the due schedules, then claims and runs jobs until the job or time budget ends. This is the recommended system cron entry, every minute.
  - `bin/charta jobs:work`: a loop for containers. It sleeps when idle, resets request-scoped state between jobs and stops cleanly on SIGTERM.
  - **Pseudo-cron**, configuration `jobs.pseudo_cron.enabled`, default `false`. When enabled, after the response is sent (`fastcgi_finish_request`), the HTTP entrypoint runs at most one bounded `jobs:run` (default 1 job, 10 s), at most once per `jobs.pseudo_cron.interval_seconds` (default 60), guarded by the same conditional update. Without `fastcgi_finish_request` it never runs.
- `cv_core_schedule` also records the time of the last trigger. `jobs:status` shows it, so an operator sees that no trigger runs (ADR-017 consequence).

### 3. Outbox

- **Per-owner tables**, like the audit log (ADR-026): each module that emits events owns `cv_<module>_outbox` and writes it in the same transaction as its data. A shared helper in `charta/database` (`OutboxTable`) gives the schema and the insert. A shared core outbox table would break the rule of section 1.
- Columns: `id` (BIGINT identity), `event_id` (UUID), `type`, `version`, `payload` (JSON, same limits as a job payload), `occurred_at`, `dispatched_at` (nullable).
- **Event types** have the form `<module>.<entity>.<verb>` in the past tense, for example `content.item.deleted`. The first segment is the module segment of the owner. Events are immutable facts with minimal context (KERNEL-SPECIFICATION §events): identifiers, not documents.
- Each module registers its outbox table in a registry `events.outbox_sources`, as it registers its audit table.
- **Subscriptions** are registered in a registry `events.subscriptions`: event type, subscriber key (`<module>.<name>`, owner segment rule) and the job type that handles it.
- **Dispatch** is a core job, `core.outbox.dispatch`, scheduled every 60 s and also enqueued (deduplicated) by `jobs:run`. For each source it reads undispatched events in order, in batches. For each event and each active subscription it enqueues a job with `dedupe_key = outbox:<source>:<event_id>:<subscriber>`. After that commit it sets `dispatched_at` in the owner's table, in a second transaction. A crash between the two commits dispatches the event again, and the dedupe key absorbs it. The delivery is **at least once**, and each subscriber job is idempotent.
- An event with no active subscription is marked dispatched. A subscriber that becomes active later does not receive past events: reconciliation (per module) covers that case.
- Order: events of one source are dispatched in `id` order. Jobs carry no global order guarantee; a subscriber that needs order checks the state it changes.

### 4. Operations, permissions and API

- CLI: `jobs:run`, `jobs:work`, `jobs:status`, `jobs:list [--status=] [--type=]`, `jobs:retry <id>` (a `dead` job back to `queued`), `jobs:cancel <id>` (a `queued` or `failed` job to `dead`).
- HTTP, read only in M3: `GET /api/v1/jobs` and `GET /api/v1/jobs/{id}` with permission `core.job.read`; `POST /api/v1/jobs/{id}/retry` with `core.job.manage`. Both permissions are granted to `admin` by the M3 baseline migration (as `core.api_docs.read` in M2). The payload is shown only to `core.job.manage`.
- Every retry and cancel writes a core audit row. `charta/core` gets its own audit table `cv_core_audit`, registered as an audit source (ADR-026 section 4).

## Options considered

| Option | Pros | Cons |
| --- | --- | --- |
| Per-owner outbox + core dispatcher (chosen) | Respects ADR-012; same pattern as the audit log | One table per emitting module; dispatch needs two commits and a dedupe key |
| One shared outbox table owned by core | One table, simpler dispatch | A module would write a core table in its transaction: breaks ADR-012 |
| Modules insert jobs directly in their transaction | No outbox | Same cross-owner transaction problem |
| Cron expressions (`dragonmantank/cron-expression`, MIT) | Familiar syntax, calendar times | A dependency for a need M3 does not have; intervals cover retention and dispatch |
| Advisory locks for the scheduler | One statement | PostgreSQL-specific; the conditional update is portable |

## Consequences

- A module that emits events needs an outbox migration and registration. Its events reach other owners after the next dispatch, typically within a minute.
- Without any trigger, jobs and events wait. `jobs:status` reports the last trigger time.
- Handlers must be idempotent. The tests of each handler run it twice.

## Security and privacy

- Job and event payloads hold no secrets. Error codes only, never messages, are stored.
- `jobs:work` and `jobs:run` run as the operator principal (ADR-026, `Principal::operator()`); a handler that acts for a user carries the user ID in its payload and checks authorization itself when the action depends on it.
- Retention of finished jobs and dispatched events is declared in the data policy (ADR-031).

## Portability

`FOR UPDATE SKIP LOCKED` exists in PostgreSQL 9.5+ and MySQL 8.0+/MariaDB 10.6+. The conditional update and the dedupe key are portable. JSON columns use `jsonb` on PostgreSQL behind the dialect.

## Tests

Claim under concurrency (two connections, no double claim), lease expiry and reclaim, retry and backoff, permanent failure, inactive type left queued, concurrency limit, dedupe, payload size and version rejection; scheduler single winner under concurrent triggers and no replay of missed slots; outbox written in the owner transaction and rolled back with it, dispatch at least once with a crash between the two commits, no duplicate subscriber jobs, events without subscribers; pseudo-cron disabled by default and bounded; CLI and API authorization in the matrix. All on PostgreSQL 18 and 19.

## Open points

- External brokers (NATS JetStream, post-1.0) keep the `JobQueue` port.
- Cron expressions, if a later feature needs calendar times.

## Maintainer approval

Pending.
