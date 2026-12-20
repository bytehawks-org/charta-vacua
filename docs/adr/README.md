# Architecture Decision Records

Each ADR records one decision, its context and its consequences. An ADR is binding only when its status is **Accepted**. **Accepted (partial)** means the decision is binding and the ADR lists the points that are still open. Open points need a new ADR revision or a follow-up ADR before contracts that depend on them are stabilized.

| Status | Meaning |
| --- | --- |
| Proposed | Drafted, not approved by the maintainer. Not binding. |
| Accepted | Approved by the maintainer. Binding. |
| Accepted (partial) | Approved and binding. Lists the open points. |
| Superseded | Replaced by a later ADR, which is linked. |
| Not drafted | The topic is known and the ADR is not written yet. |

## Index

| ID | Title | Status | Requirements |
| --- | --- | --- | --- |
| [ADR-001](ADR-001-runtime-baselines.md) | Runtime baselines and database engine scope | Accepted | R02 |
| [ADR-002](ADR-002-license.md) | Project license | Accepted (partial) | R06 |
| [ADR-003](ADR-003-module-lifecycle.md) | Module and extension lifecycle | Accepted (partial) | R03, R09 |
| [ADR-004](ADR-004-persistence-transactions-migrations.md) | Persistence, transactions and schema migrations | Accepted (partial) | R02, R08, R09 |
| ADR-005 | Multisite and multitenant topology | Not drafted (post-1.0) | R07 |
| [ADR-006](ADR-006-canonical-content-format.md) | Canonical content document format | Accepted (partial) | R05, R14 |
| [ADR-007](ADR-007-identity-authentication-rbac.md) | Identity, authentication and RBAC | Accepted (partial) | R11, R12 |
| [ADR-008](ADR-008-extension-trust-distribution.md) | Extension trust model, packaging and distribution | Accepted (partial) | R03, R09 |
| [ADR-009](ADR-009-hosting-profiles-updates.md) | Hosting profiles, packaging and core updates | Accepted (partial) | R02 |
| [ADR-010](ADR-010-openapi.md) | OpenAPI contract and Swagger UI (revision 2) | Accepted (partial) | R01 |
| [ADR-011](ADR-011-identifiers.md) | Identifiers: UUID and BIGINT | Accepted (partial) | R08 |
| [ADR-012](ADR-012-ownership-deletion.md) | Data ownership, foreign keys and deletion | Accepted (partial) | R09 |
| [ADR-013](ADR-013-custom-functions-shortcodes.md) | Custom functions and shortcodes | Accepted (partial) | R03, R04 |
| [ADR-014](ADR-014-frontends-rendering.md) | Frontends, rendering and Full Site Visual Editor | Accepted (partial) | R05 |
| [ADR-015](ADR-015-i18n.md) | Internationalization and content translation | Accepted (partial) | R14 |
| [ADR-016](ADR-016-file-storage.md) | File storage | Accepted (partial) | R15 |
| [ADR-017](ADR-017-background-jobs.md) | Background jobs, scheduling and queues | Accepted (partial) | R16 |
| [ADR-018](ADR-018-data-policy.md) | Data retention and privacy policy model | Accepted (partial) | R17 |
| [ADR-019](ADR-019-strict-json-parser.md) | Strict JSON parsing with duplicate-key detection | Accepted | R14 |
| [ADR-020](ADR-020-kernel-contracts-m0.md) | Kernel contracts for M0 (errors, container, manifest, lifecycle) | Accepted | R03, R09, R14 |
| [ADR-021](ADR-021-i18n-catalogs.md) | Interface message catalogs (M0, revision 2: key convention) | Accepted (revision 2, 2026-12-13) | R14 |
| [ADR-022](ADR-022-http-cli-entrypoints.md) | HTTP and CLI entrypoints, error responses (M0) | Accepted | R01, R09, R14 |
| [ADR-023](ADR-023-database-package-migrator.md) | Database package and migrator (M1) | Accepted | R02, R08, R09 |
| [ADR-024](ADR-024-content-module-m1.md) | Content module, content types and local API (M1) | Accepted | R01, R05, R08, R09, R14 |
| [ADR-025](ADR-025-identity-authentication-m2.md) | Local identity, authentication and sessions (M2) | Accepted | R11, R12 |
| [ADR-026](ADR-026-rbac-audit-m2.md) | Role-based authorization and audit log (M2) | Accepted | R09, R11 |
| [ADR-027](ADR-027-publishing-preview-m2.md) | Publishing and protected preview (M2) | Accepted | R05, R11 |
| [ADR-028](ADR-028-jobs-scheduler-outbox-m3.md) | Jobs, scheduler and outbox (M3) | Proposed | R09, R16 |
| [ADR-029](ADR-029-storage-media-m3.md) | Storage port and media module (M3) | Proposed | R05, R09, R15 |
| [ADR-030](ADR-030-taxonomy-m3.md) | Taxonomy module (M3) | Proposed | R05, R09, R14 |
| [ADR-031](ADR-031-data-policy-m3.md) | Data policy model, retention and account erasure (M3) | Proposed | R09, R17 |

## Template

```markdown
# ADR-NNN: Title

- **Status:** Proposed | Accepted | Accepted (partial) | Superseded by ADR-XXX
- **Date:** YYYY-MM-DD
- **Requirements:** Rxx

## Context
## Options considered
## Decision
## Consequences
## Security and portability implications
## Migration and recovery
## Tests
## Open points
```
