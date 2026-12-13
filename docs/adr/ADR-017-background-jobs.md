# ADR-017: Background jobs, scheduling and queues

- **Status:** Accepted (partial)
- **Date:** 2026-12-13
- **Requirements:** R16

## Context

Several features need deferred work: outbox delivery (ADR-012), extension cleanup, scheduled publishing, image derivatives, reconciliation. Shared PHP hosting often has no persistent worker process. The maintainer chose a WordPress-like approach now, with a design that allows queue managers such as NATS later.

## Decision

- One **job queue port** and one **scheduler**, both owned by the kernel infrastructure.
- Default adapter: **database-backed queue** on PostgreSQL (`SELECT ... FOR UPDATE SKIP LOCKED`), in the same database. It needs no extra service.
- Triggers, in order of preference:
  1. a system cron that runs `bin/charta jobs:run` (recommended for every production deployment);
  2. a **pseudo-cron** triggered by web requests: a bounded run after the response is sent, when the platform allows it (for example `fastcgi_finish_request`), with a lock and a time budget. This is the same idea as WP-Cron. It can be disabled.
  3. a long-running worker (`bin/charta jobs:work`) for container deployments. It resets request-scoped state between jobs.
- Delivery is at least once. Handlers are idempotent. Retries use a limit and backoff. Failed jobs stay visible for inspection and retry.
- No network call inside a database transaction. Jobs that call external systems run after commit.
- **Future adapters:** the port must allow an external broker without changes to job handlers. NATS JetStream (Apache-2.0) is the first candidate, on the post-1.0 roadmap.

## Consequences

- Scheduled work is delayed when no trigger runs. The admin UI shows the time of the last run.

## Open points

- Job payload format and versioning.
- Job priority and concurrency limits per job type.
