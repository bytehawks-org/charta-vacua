# ADR-026: Role-based authorization and audit log (M2)

- **Status:** Proposed
- **Date:** 2026-12-15
- **Requirements:** R09, R11
- **Builds on:** [ADR-007](ADR-007-identity-authentication-rbac.md), [ADR-012](ADR-012-ownership-deletion.md), [ADR-025](ADR-025-identity-authentication-m2.md)

## Context

ADR-007 requires native RBAC with deny by default, checks on the server per resource and action, and an audit of changes. The maintainer confirmed the initial roles admin, editor, author and reader. ADR-012 forbids a transaction that spans owners. That rule shapes the audit log: each module changes its data in its own transaction, so a single shared audit table written in the same transaction would break the rule.

## Decision

### 1. Permissions

- A permission is a string `<module>.<resource>.<action>`, for example `content.item.publish`. The first segment is the module segment of its owner, as in message keys (ADR-021 revision 2).
- Modules declare their permissions through the registry `auth.permissions`, with a label message key. A permission that no active module declares is never granted, even when a role lists it, so a disabled module's permissions are inactive.
- There are no wildcards and no superuser flag. The `admin` role holds an explicit list.

### 2. Roles and assignments

- Tables in `charta/identity`: `cv_identity_role` (`key`, label key, `builtin`), `cv_identity_role_permission` (`role_key`, `permission`) and `cv_identity_user_role` (`user_id`, `role_key`).
- The first migration seeds the four built-in roles with these permissions:

| Role | Permissions (M2) |
| --- | --- |
| `reader` | read published content |
| `author` | reader + create items; update and delete **own** drafts; preview own drafts |
| `editor` | author + update, delete and preview **any** item; publish and unpublish |
| `admin` | editor + manage users, roles, tokens of other users; read the audit log |

- The exact content permissions per role are in [ADR-027 §3](ADR-027-publishing-preview-m2.md#3-permissions-of-chartacontent).
- Built-in roles can be changed but not deleted. New permissions from later modules are not added to any role automatically: an administrator grants them (deny by default).
- A user can hold several roles. The effective set is the union.

### 3. Checks

- The contract is `Authorizer::decide(Principal $principal, string $permission, ?ResourceRef $resource = null): Decision`. `ResourceRef` carries the resource type, ID and owner user ID when ownership matters.
- **Ownership rules** are permissions with the `_own` suffix (`content.item.update_own`). The authorizer grants `x_own` only when `ResourceRef` names the principal as owner. A module never decides ownership by itself.
- Use cases call the authorizer before any change, inside the application layer. HTTP and CLI never skip it (Kernel specification). The CLI acts as the operator principal, which has every permission, because shell access is the trust boundary (ADR-025 §2). Each CLI action is still audited, as actor kind `cli`.
- A denial throws `identity.access.denied` and gives 403. When reading a resource the principal may not see, the API answers 404, not 403, so that the response does not confirm that the resource exists.
- A test matrix in the repository lists every protected operation with an allowed and a denied role. A CI test fails when a route has no entry (negative tests for every operation, Foundation §9.1).

### 4. Audit log

- **One audit table per owner**: `cv_<module>_audit`, with a common schema: `id uuid` (v7), `occurred_at`, `actor_id` (nullable), `actor_kind` (`user`, `token`, `cli`, `system`), `action` (a permission or event name), `resource_type`, `resource_id`, `outcome` (`success`, `denied`, `failure`), `correlation_id`, `details jsonb`.
- A successful change writes its audit row **in the same transaction** as the change, in the owner's own table. This keeps the audit exact without a cross-owner transaction (ADR-012).
- A denial or a failure is recorded in a separate short transaction of the same owner, because the main transaction rolls back.
- `packages/database` provides the shared writer (`AuditTable`) and the migration helper that creates the table with the common schema. Each module owns and migrates its own audit table.
- **Reading:** each owner contributes an `AuditSource` to the registry `audit.sources`. The audit query service merges the sources by `(occurred_at, id)`, with cursor pagination. Access needs `identity.audit.read`. API: `GET /api/v1/audit`. CLI: `audit:list`.
- `details` never holds secrets, passwords, tokens or content bodies. It holds IDs, changed field names and state transitions only.
- The runtime role has `INSERT` and `SELECT` on audit tables and no `UPDATE` or `DELETE` in the hardened profile (M6). Retention follows the data policy (ADR-018, M3). Until then, audit rows are kept.

## Options considered

| Option | Pros | Cons |
| --- | --- | --- |
| **Per-owner audit tables (chosen)** | Atomic with the change; respects ADR-012 | Reading merges several sources |
| One shared audit table, same transaction | Simple reading | Every module writes into one owner's table: a cross-owner transaction |
| Shared table through the outbox | Respects ADR-012 | The outbox is an M3 deliverable; audit would be delayed and could lag |
| Superuser flag for admin | Simple | Bypasses deny by default; hidden privileges |

## Consequences

- Every module with protected operations declares permissions and owns an audit table.
- `charta/content` gets `cv_content_audit` and calls the authorizer in every use case.

## Security implications

- Implements TM-08 (deny by default, server-side checks) and supports TM-42 (listeners cannot change security decisions, because decisions happen in use cases).
- Personal data in the audit: actor IDs and resource IDs only. No IP address and no user agent.

## Tests

Permission declaration and inactive permissions; role union; `_own` rules with a matching and a different owner; 404 for unreadable resources; the authorization matrix with an allowed and a denied case for every protected operation; audit row in the same transaction (rolled back together with a failed change); denied attempts recorded; merged audit reading with a cursor across two owners; no secret in `details`.

## Open points

- Group-to-role mapping for SSO (post-1.0).
- Field-level permissions (not planned before a concrete need).
