# ADR-026: Role-based authorization and audit log (M2)

- **Status:** Accepted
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

## Implementation notes (M2)

Status stays Accepted. Implemented on 2026-12-18 (E15).

- **Registries.** `auth.permissions` (service `core.permission_registry`, entries `PermissionDefinition`, declared in `Application::boot()`). `audit.sources` (service `core.audit_sources`). A permission that no active module declares is never granted; the check is in `RbacAuthorizer`.
- **Permissions.** Identity: `identity.user.read`, `identity.user.manage`, `identity.role.manage`, `identity.token.manage`, `identity.audit.read`. Content: the nine of [ADR-027 section 3](ADR-027-publishing-preview-m2.md#3-permissions-of-chartacontent). There is no wildcard and no superuser flag.
- **Tables.** `cv_identity_role`, `cv_identity_role_permission`, `cv_identity_user_role` (identity migration `0005_roles`, built-in roles seeded). A PostgreSQL trigger refuses the deletion of a built-in role. Audit: `cv_identity_audit` (identity `0006_audit`) and `cv_content_audit` (content `0002_publishing_audit`). The writer is `AuditTable` in `packages/database`.
- **Contracts.** `Authorizer` (`decide`, `authorize`) with the implementation `RbacAuthorizer`. Types: `ResourceRef`, `Decision`, `DecisionReason`, `AccessDenied` (`identity.access.denied`, 403). `RbacAuthorizer` caches effective permissions per principal in a `WeakMap`; no cache survives the request.
- **Operator.** The CLI runs as `Principal::operator()`, with the nil UUID as user ID, which no stored user has. `Principal::isOperator()` identifies it. No HTTP authenticator can produce the CLI kind (test `OperatorPrincipalIsCliOnlyTest`).
- **Role changes.** `RoleService` checks `identity.role.manage`. The CLI role commands run as the operator. Role editing has no HTTP API; custom roles exist only in the database.
- **Last administrator.** `LastAdminGuard` locks the active `admin` rows. It refuses the revocation of the last `admin` role and the disabling of the last active `admin` (`identity.role.last_admin`, 409).
- **Read denial.** An unreadable resource answers 404, not 403. For identity: one user and its tokens (`identity.user.not_found`). For content: items and draft endpoints. The denial is still audited.
- **Denial order.** The API checks the permission before it validates the body. A denial is audited before validation.
- **Matrix.** `tests/fixtures/authz/AuthorizationMatrix.php` lists each protected operation with an allowed and a denied role. `pending` is empty. `tests/unit/OpenApi/RouteCoverageTest` checks the routes against the documented operations.
- **Audit events (identity).** `identity.user.{create,update,disable,enable,password_set}`, `identity.password.{change,reset,reset_issue}`, `identity.auth.{login,logout,logout_all}`, `identity.token.{create,revoke}`, `identity.mfa.{enable,disable,recovery_regenerate,reset,verify}`, `identity.role.{grant,revoke,permission_add,permission_remove}`. Denials use the permission name as action. A failed login of an existing user is recorded.
- **Audit.** Rows carry the actor (`user`, `token`, `cli`, `system`). The operator is stored with a NULL actor ID. `details` holds IDs, field names and state changes. A key that contains `password`, `token`, `secret`, `code` or `csrf` is rejected, except `tokenId`. The read path is `GET /api/v1/audit` (`identity.audit.list`, cursor paging) and `audit:list` (JSON lines, last line `{"nextCursor":...}`). The merge reads the sources, sorts in PHP, and has no per-source access control.
- **Known limits.** Successful reads are not audited. A login with an unknown username has no actor and is not audited. There is no retention for audit rows (ADR-018). Permission checks read the database on each request. A denial inside a use-case transaction rolls back with that transaction; the denial row itself uses its own transaction.
- **Baseline grant (M2).** Identity migration `0007_api_docs_permission` grants `core.api_docs.read` (module `charta/core`, see ADR-010 revision note) to `admin`. This is the only automatic grant. A permission from a later module is granted to no role until an administrator adds it (`role:permission:add`). Later migrations must not add grants for other modules.
- **Verification.** PostgreSQL 18 and 19 suites: `IdentityAuthorizationMatrixPg18Test` and `Pg19Test`, `ContentAuthzPg18Test` and `Pg19Test`, `IdentityAuditPg18Test` and `Pg19Test`, `IdentityAuditHttpPg18Test` and `Pg19Test`, `IdentityUserAdminPg18Test` and `Pg19Test`. Unit tests: `tests/unit/Identity/Authz/`, `tests/unit/Identity/Audit/`.
