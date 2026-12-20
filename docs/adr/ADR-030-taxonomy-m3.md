# ADR-030: Taxonomy module (M3)

- **Status:** Proposed
- **Date:** 2026-12-18
- **Requirements:** R05, R09, R14
- **Builds on:** [ADR-012](ADR-012-ownership-deletion.md), [ADR-015](ADR-015-i18n.md), [ADR-024](ADR-024-content-module-m1.md), [ADR-026](ADR-026-rbac-audit-m2.md), [ADR-028](ADR-028-jobs-scheduler-outbox-m3.md)

## Context

The Foundation lists taxonomies in the editorial domain (§5) and in M3. ADR-024 postponed taxonomies and media relations to M3, and ADR-015 left the translation of taxonomies open. Content items are per locale: each translation is its own item in a translation group (ADR-024).

## Decision

### 1. Module and ownership

- A core module `charta/taxonomy` (`packages/taxonomy`) requires `charta/content` and `charta/identity`. It owns every `cv_taxonomy_*` table. Content does not know taxonomy, so there is no foreign key from core content to taxonomy and none from taxonomy to content (ADR-012): an assignment references the content item by UUID.
- Taxonomy calls the public contract of content to check that an item exists, its type and the caller's right to update it. It never reads `cv_content_*` tables.

### 2. Vocabularies

- A vocabulary is declared, not created at run time: JSON files in `packages/taxonomy/vocabularies/` (same loader rules as content types: strict JSON, duplicate keys rejected). Extensions contribute vocabularies through a registry `taxonomy.vocabularies` from M5; in M3 only the core files exist.
- Fields: `key` (`[a-z][a-z0-9_]{1,63}`), `labelKey`, `hierarchical` (bool), `maxDepth` (default 6, hierarchical only), `contentTypes` (list of content type keys it applies to), `multiple` (bool: several terms per item or one).
- Core vocabularies: `category` (hierarchical, multiple) and `tag` (flat, multiple), both for the core content types.

### 3. Terms

- `cv_taxonomy_term`: `id` (UUID), `vocabulary`, `parent_id` (self foreign key, same vocabulary, nullable), `position`, `created_at`, `updated_at`, `lock_version`.
- `cv_taxonomy_term_text`: `(term_id, locale)` primary key, `name`, `slug`, `description`. Unique `(vocabulary, locale, slug)`; the vocabulary is copied into the row so that the unique constraint works without a join. A term is language-neutral and has a name per locale, so `category: News` is one term in every language. This closes the ADR-015 open point for taxonomies.
- Slugs follow the content slug rules (ADR-024). A missing locale falls back through the BCP 47 chain at read time (ADR-015); the API marks a fallback.
- **Hierarchy:** a move checks that the new parent is in the same vocabulary, is not the term itself or a descendant, and keeps the depth within `maxDepth`. The check and the update run in one transaction with the moved subtree locked (`FOR UPDATE` on the term rows of the path), so two concurrent moves cannot create a cycle.
- **Delete** of a term with children is refused (`taxonomy.term.has_children`, 409). A term with assignments can be deleted; its assignments are deleted with it in the same transaction (same owner).

### 4. Assignments

- `cv_taxonomy_assignment`: `term_id` (foreign key, same owner), `content_id` (UUID, no foreign key), `vocabulary` (copied for the per-vocabulary checks), `position`, `assigned_at`, `assigned_by`. Primary key `(term_id, content_id)`.
- `PUT /api/v1/contents/{id}/terms/{vocabulary}` replaces the terms of one vocabulary for one item (a list of term IDs). `GET /api/v1/contents/{id}/terms` lists them per vocabulary. The routes belong to `charta/taxonomy`.
- The caller needs the right to update the item (`content.item.update` or `content.item.update_own`, checked through the content contract) and `taxonomy.term.assign`. The vocabulary must apply to the item's type, and `multiple: false` allows one term. Assignments are per item, that is per locale, like publishing (ADR-027).
- Assignments are not part of content revisions in M3: they are current state, audited in `cv_taxonomy_audit`.
- **Cleanup:** content writes the outbox event `content.item.deleted` (ADR-028) in its delete transaction. Taxonomy subscribes with the idempotent job `taxonomy.assignment.cleanup`, which deletes the item's assignments. Until the job runs, the dangling assignment is harmless: reads of an item's terms go through content, which no longer returns the item.
- Listing items by term (`GET /api/v1/terms/{id}/contents`) returns content IDs only in M3, filtered by the caller's read scope through the content contract. Public listing pages wait for the frontend (M4).

### 5. Operations and permissions

| Operation | Permission |
| --- | --- |
| `GET /api/v1/vocabularies`, `GET /api/v1/vocabularies/{key}/terms` (tree or flat, cursor) | `taxonomy.term.read` |
| `POST /api/v1/vocabularies/{key}/terms`, `PATCH /api/v1/terms/{id}` (texts per locale, parent, position; `If-Match`), `DELETE /api/v1/terms/{id}` (`If-Match`) | `taxonomy.term.manage` |
| Assignment routes (section 4) | `taxonomy.term.assign` plus the content update right |

The M3 baseline migration grants `taxonomy.term.read` to every built-in role, `taxonomy.term.assign` to author, editor and admin, and `taxonomy.term.manage` to editor and admin. CLI: `taxonomy:vocabulary:list`, `taxonomy:term:list`, `taxonomy:term:create`, `taxonomy:term:delete`.

## Options considered

| Option | Pros | Cons |
| --- | --- | --- |
| Language-neutral term with texts per locale (chosen) | One term per concept; assignments do not depend on the locale of the term | A missing translation needs a fallback |
| Terms per locale in translation groups, like content | Same model as content | Each translation of an item must pick the matching term in its locale; more joins and more errors |
| Vocabularies created at run time by administrators | Flexible | Needs a vocabulary editor, permissions and migrations of declared types; not needed in M3 |
| Terms inside the content document | No new tables | No shared term identity; listing by term needs a JSON scan |

## Consequences

- Content gets one new behaviour: the outbox event on delete (and the outbox table it needs).
- Administrators cannot create new vocabularies in M3; a deployment adds one with a vocabulary file in an extension from M5.

## Security

Default-deny permissions; assignment needs the content update right, so taxonomy cannot be used to change items a user cannot edit; term listings by content respect the read scope.

## Tests

Vocabulary loader (strict JSON, duplicates, unknown content type); term CRUD with locale texts and slug uniqueness per locale; hierarchy: cycle and depth refused, two concurrent moves, delete with children refused; assignment: type and `multiple` rules, the content update right, cleanup job after content delete run twice; read scope on listing by term; authorization matrix rows.

## Open points

- Run-time vocabularies and extension vocabularies (M5).
- Public term pages and term-based listings (M4).

## Maintainer approval

Pending.
