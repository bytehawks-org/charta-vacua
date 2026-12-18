# ADR-027: Publishing and protected preview (M2)

- **Status:** Accepted
- **Date:** 2026-12-15
- **Requirements:** R05, R11
- **Builds on:** [ADR-014](ADR-014-frontends-rendering.md), [ADR-024](ADR-024-content-module-m1.md), [ADR-026](ADR-026-rbac-audit-m2.md)

## Context

M1 stores drafts as immutable revisions and leaves `published_revision_id` empty. M2 adds publishing and protected preview (Foundation §12, ADR-014: "protected preview, atomic publishing of revisions"). The maintainer chose a simple workflow on 2026-12-15: draft and published, with permissions deciding who publishes. Scheduled publishing waits for jobs (M3).

## Decision

### 1. States

The state of an item is derived from its columns. There is no separate state column.

| State | Condition |
| --- | --- |
| `draft` | `published_revision_id` is null |
| `published` | `published_revision_id` equals `current_revision_id` |
| `published_with_changes` | `published_revision_id` is set and differs from `current_revision_id` |

A migration adds `published_at` and `published_by` (user UUID, no foreign key) to `cv_content_item`.

### 2. Operations

| Method and path | Effect | Permission |
| --- | --- | --- |
| `POST /api/v1/contents/{id}/publish` | Sets `published_revision_id` to the given revision number, or to the current revision by default | `content.item.publish` |
| `POST /api/v1/contents/{id}/unpublish` | Clears `published_revision_id` | `content.item.publish` |
| `GET /api/v1/contents/{id}/preview` | The current revision (or `?revision=n`) with its document, for rendering | `content.draft.read` or `content.draft.read_own` |

- Publishing is **one `UPDATE` of one row** in one transaction, together with the `lock_version` increment and the audit row. Readers see the old or the new published revision, never a mix. Revisions are not changed.
- Both operations need `If-Match` (ADR-024). Publishing a revision number that does not belong to the item gives 422.
- Publishing works per item, that is per locale. Publishing a whole translation group together is a later feature.
- CLI: `content:publish <id> [--revision=n]` and `content:unpublish <id>`.

### 3. Permissions of `charta/content`

| Permission | Meaning |
| --- | --- |
| `content.item.read` | Read published items and their published revision |
| `content.draft.read`, `content.draft.read_own` | Read current and older revisions, and preview |
| `content.item.create` | Create items |
| `content.item.update`, `content.item.update_own` | Save new revisions |
| `content.item.delete`, `content.item.delete_own` | Delete items |
| `content.item.publish` | Publish and unpublish |

Role mapping (refines the table of ADR-026): `reader` has `content.item.read`. `author` adds `create`, `update_own`, `draft.read_own` and `delete_own`. `delete_own` is limited to items that were never published. `editor` adds `update`, `draft.read`, `delete` and `publish`. `admin` has all of them.

- The owner of an item, for the `_own` rules, is the author of its first revision (`author_id`, filled from M2 on). Items created in M1 have no owner, so only `_own`-free permissions apply to them.
- A delete of a published item needs `content.item.delete`. `delete_own` is not enough.

### 4. Read rules

- `GET /api/v1/contents` and `GET /api/v1/contents/{id}` return the published revision to a principal with `content.item.read` only. They return the current revision to a principal who can read drafts. The response states which revision it is.
- A principal without any read permission on an item gets 404 (ADR-026 §3).

### 5. Preview

- In M2, preview is an authenticated API call (session or token). The response carries `Cache-Control: private, no-store`.
- Shareable preview links and the Next.js draft mode integration are M4 subjects. They will use short-lived tokens bound to one item and revision.
- No public route serves unpublished content.

## Options considered

| Option | Pros | Cons |
| --- | --- | --- |
| **Derived states (chosen)** | One source of truth; atomic publish is one row update | Review workflows need a later extension |
| Review workflow (draft → review → approved → published) | Fits editorial teams | Larger scope and more tests; not needed for M2 |
| Separate published copy table | Fast public reads | Two copies to keep consistent; revisions already immutable |

## Consequences

- The content API and CLI check permissions in every use case (ADR-026).
- Frontends (M4) read published revisions through the same API, with `content.item.read`. Anonymous public delivery is decided in M4.

## Security implications

Implements TM-13 (no unauthenticated preview of drafts). Publishing and unpublishing are audited with the revision number.

## Tests

State derivation in all three states; publish the current and an older revision; unpublish; `If-Match` on both; a revision of another item gives 422; concurrent publish and revise (one stale); read rules for reader, author and editor, including 404 for drafts; `_own` rules with the first revision's author; `delete_own` refused after publishing; preview headers; audit rows for publish and unpublish; CLI commands.

## Open points

- Scheduled publishing (M3, jobs).
- Publishing a translation group together.
- Shareable preview links (M4).
- Slug history and redirects for published URLs (M4).

## Implementation notes (M2)

Status stays Accepted. Implemented on 2026-12-18 (E15).

- **Columns.** Migration `packages/content/migrations/pgsql/0002_publishing_audit.sql` adds `published_at`, `published_by` and `first_published_at` to `cv_content_item`, beside `published_revision_id`. `first_published_at` is not named in section 1; it drives the `delete_own` rule (section 3). CHECK constraints keep `published_revision_id` and `published_at` paired. A composite foreign key makes a published revision belong to its item (`UNIQUE (id, item_id)` on revisions). The `current_revision_id` pointer has no composite foreign key (insert order), so it stays an application rule.
- **Owner.** The owner for `_own` rules is `author_id` of revision 1 (`cv_content_revision`), not a column of the item. Items created before M2 or by the CLI have no owner, so `_own` permissions never match them.
- **API shape.** The item has `state` (`draft`, `published`, `published_with_changes`), `publishedAt`, `publishedBy`. A revision has `kind` (`published`, `current`, `historic`) in the preview. A principal without draft read sees `state` `published`, `currentRevisionId` null and `publishedBy` null.
- **Operations.** `POST /api/v1/contents/{id}/publish` (optional body `{"revision": n}`, operation `content.publish`), `POST .../unpublish` (`content.unpublish`), `GET .../preview[?revision=n]` (`Cache-Control: private, no-store`). Publish and unpublish require `If-Match` (428 when missing, 412 when stale). The stale check runs before 422 and 409. A revision number the item lacks gives 422 `content.publish.invalid_revision`. Unpublishing an item that is not published gives 409 `content.publish.not_published`.
- **Draft endpoints.** Preview and the revision endpoints answer 404 to a principal without draft read. A published item is therefore hidden from such a principal on these endpoints. A list with no read scope answers 200 with an empty page.
- **Delete.** `delete_own` is refused once `first_published_at` is set. It stays set after unpublishing.
- **CLI.** `content:publish <id> [--revision=n]`, `content:unpublish <id>`. The operator is stored with a NULL actor.
- **Audit.** `cv_content_audit` records `content.item.create`, `.revise`, `.delete`, `.publish`, `.unpublish` (the publish row has the revision number). A denial row uses the permission name as action, with `details.reason`, and `details.hidden` for a 404.
- **Known limits.** There is no "published view" of older revisions. The publish race test runs in sequence (revise, then stale publish); parallel execution is not tested.
- **Verification.** `ContentAuthzPg18Test` and `ContentAuthzPg19Test`, API and CLI publishing tests, migration tests (content migration rows, `cv_content_audit`), `tests/unit/Content/Domain/Content/ReadScopeAndStateTest.php`.
