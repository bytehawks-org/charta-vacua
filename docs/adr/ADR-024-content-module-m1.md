# ADR-024: Content module, content types and local API (M1)

- **Status:** Accepted
- **Date:** 2026-12-13
- **Requirements:** R01, R05, R08, R09, R14
- **Builds on:** [ADR-006](ADR-006-canonical-content-format.md), [ADR-015](ADR-015-i18n.md), [ADR-023](ADR-023-database-package-migrator.md)

## Context

M1 is the first content slice: content types, locale-aware content with translation groups, revisions and drafts, a CLI and a local API, the generated OpenAPI and localized errors (Foundation §12). It stays local and not exposed until the M2 security controls exist. The maintainer decided on 2026-12-13 that content types are declarative JSON.

## Decision

### 1. Module

- New core module `charta/content` in `packages/content` (manifest, `src/`, `locales/`, `migrations/pgsql/`, `content-types/`, `openapi/`). It is a core module: always active (ADR-003), because a CMS without content has no function.
- Layers inside the module: `Domain` (entities, value objects, invariants, no PDO or HTTP), `Application` (use cases, which own the transactions), `Infrastructure/Persistence` (repositories with explicit SQL), `Presentation/Http` and `Presentation/Cli`. The CLI and HTTP call the same use cases. There are no internal HTTP calls.

### 2. Data model (PostgreSQL, prefix `cv_content_`)

| Table | Key | Main columns | Rules |
| --- | --- | --- | --- |
| `cv_content_translation_group` | `id uuid` | `created_at` | Deleted with its last item |
| `cv_content_item` | `id uuid` | `translation_group_id` (FK), `type`, `locale`, `slug`, `current_revision_id`, `published_revision_id` (null until M2), `lock_version bigint`, `created_at`, `updated_at` | Unique (`translation_group_id`, `locale`); unique (`type`, `locale`, `slug`) |
| `cv_content_revision` | `id uuid` | `item_id` (FK, cascade on item delete), `number int`, `title`, `fields jsonb`, `document jsonb`, `document_hash`, `created_at`, `author_id uuid` (null until M2) | Unique (`item_id`, `number`); never updated |

- All IDs are UUIDv7 (ADR-011, ADR-023). Foreign keys stay inside the owner `charta/content` (ADR-012).
- **No content type table.** Types are definitions in files (§3). `type` is a text column checked by the application. Content whose type definition disappears is kept and reported as `content.type_unknown`, as unknown blocks are kept (ADR-006).
- **Revisions are immutable.** The repository has no `UPDATE` or `DELETE` statement for revisions, except the cascade when the item is deleted. A test checks this. A database trigger is not used in M1, to keep the invariant in one place (application). This is revisited with the hardened profile.
- **Drafts.** Saving creates a new revision and moves `current_revision_id`. Publishing (`published_revision_id`) is M2.
- **Optimistic concurrency.** `lock_version` increments on each change. The API exposes it as an `ETag`, and modifying requests need `If-Match`.
- **Deletion.** In M1 an item is deleted with its revisions. Retention and erasure follow the data policy model later (ADR-018).
- *Portability note:* `jsonb` and `uuid` map to `JSON` and `BINARY(16)` on the post-1.0 engines (ADR-011). No invariant depends on a `jsonb` operator.

### 3. Content type definitions

- Files `<module root>/content-types/<name>.json`, strict JSON (ADR-019), validated against a definition schema in the repository:

```json
{
  "contentType": 1,
  "id": "core/article",
  "version": 1,
  "label": "content.type.label.article",
  "fields": {
    "summary": { "type": "text", "required": false, "maxLength": 500, "label": "content.field.label.summary" }
  },
  "document": { "blocks": ["core/paragraph", "core/heading", "core/list", "core/quote", "core/code"] }
}
```

- `id` is `<prefix>/<name>`. `core/` is reserved for the core distribution, as for block types. Extensions register types in M5.
- Field types in M1: `text`, `integer`, `boolean`, `datetime` (RFC 3339, UTC) and `reference` (UUID of another content item, no foreign key). Each field definition compiles to JSON Schema, and `opis/json-schema` validates `fields`.
- Labels are message keys of the type's owner (ADR-021).
- M1 ships two types: `core/page` and `core/article`.

### 4. Locales, slugs and fallback

- Content locales are configured separately from interface locales: `content.locales` (default `["en"]`) and `content.default_locale` (default `en`). A content item's locale must be one of them.
- A slug is NFC-normalized, lowercase letters, marks and digits in any script, separated by single hyphens, at most 200 bytes. Without an explicit slug, it is derived from the title. A collision is an error, never a silent suffix.
- Fallback is explicit configuration (`content.fallback`, for example `{"it-CH": ["it", "en"]}`). M1 implements and tests the resolver. Public delivery, which applies fallback, comes in M4. The API never falls back silently: a missing translation is 404 with `content.translation_missing`.

### 5. Blocks in M1

The core block catalogue of M1 is `core/paragraph`, `core/heading` (levels 2–6), `core/list` with `core/list-item`, `core/quote` and `core/code`, with the marks `core/bold`, `core/italic`, `core/code`, `core/link` and `core/lang` (ADR-006). `core/image` waits for media (M3). `core/html` waits for permissions (M2). M1 has no renderer, so the HTML sanitizer choice moves to the milestone of the first renderer.

### 6. Local API (`/api/v1`)

| Method and path | Operation |
| --- | --- |
| `GET /api/v1/content-types` | List types |
| `GET /api/v1/contents` | List items; filters `type`, `locale`, `translationGroup`; cursor pagination |
| `POST /api/v1/contents` | Create an item and its first revision; a new or an existing translation group |
| `GET /api/v1/contents/{id}` | Item with its current revision |
| `DELETE /api/v1/contents/{id}` | Delete an item (`If-Match`) |
| `GET /api/v1/contents/{id}/revisions` | List revisions (metadata only) |
| `POST /api/v1/contents/{id}/revisions` | Save a new revision (`If-Match`) |
| `GET /api/v1/contents/{id}/revisions/{number}` | One revision |

- Pagination: `limit` (default 20, maximum 100) and an opaque `cursor`. Items are ordered by ID, which is time-ordered (UUIDv7).
- Validation errors: 422 problem+json with `errors` (JSON pointer and code, never the submitted value, ADR-022). A missing `If-Match` gives 428, and a stale one gives 412.
- Request bodies are validated with JSON Schemas taken from the OpenAPI fragments, so the document and the validation cannot diverge.
- **Exposure guard.** Until M2, every `/api/` route answers 403 `http.api_disabled`, unless `http.api.unauthenticated_local` is true. That flag is false by default, and the example configuration explains that it is for local development only. The development `web` service already binds to `127.0.0.1`. `/healthz` and `/readyz` are not affected.

### 7. CLI

`content:type:list`, `content:list`, `content:show <id>`, `content:create <file.json>`, `content:revise <id> <file.json>` and `content:delete <id>`. The JSON input has the API request body format. The commands run the same use cases as the API.

## Options considered

| Option | Pros | Cons |
| --- | --- | --- |
| **Declarative JSON types (chosen)** | No code runs; validated; usable later by Studio | Custom validation logic needs a later extension point |
| PHP type classes | Flexible | Code execution; less portable to Studio |
| Content type table | Database-level integrity | Two sources of truth for a definition |
| Revision trigger | Database-level immutability | PostgreSQL-specific code; a second place for the invariant |

## Consequences

- The kernel gets a second core module. The composition root lists both.
- The OpenAPI document grows with the content operations. The route coverage and response tests apply to them.
- New message keys under `content.*` in the `charta/content` catalogs (en and it, ADR-021 revision 2).

## Security and portability implications

- The API has no authentication in M1. The exposure guard and the default-off flag keep it closed (THREAT-MODEL TM-08 is an M2 control). The M1 slice is never deployed outside development.
- Every list operation is paginated (TM-25). Every query binds its values (TM-22).
- Content text is stored as data. Nothing is rendered or executed in M1.

## Migration and recovery

The first content migrations create the three tables. A later change follows ADR-023 (forward only, expand and contract, ADR-009).

## Tests

Real PostgreSQL 18 and 19: unique constraints (slug per type and locale, one item per locale in a group), revision immutability, cascade on delete, optimistic concurrency, cursor pagination; unit tests for type definitions, field validation, slugs, locale and fallback resolution; API contract tests against the OpenAPI document, including 403 with the guard on, 412, 422 and 428; CLI tests for each command.

## Open points

- Custom field validation beyond JSON Schema (extension point, M5).
- Taxonomies and media relations (M3).
- Publishing workflow and preview (M2).

## Implementation notes (M1)

- **Code and migration.** `packages/content` (module `charta/content`, always active). The migration is `migrations/pgsql/0001_create_content.sql`, with the tables `cv_content_translation_group`, `cv_content_item` and `cv_content_revision`. The database is therefore required for `/readyz` (see [ADR-023](ADR-023-database-package-migrator.md) implementation notes).
- **Content types.** Files `content-types/<name>.json` with the ID `core/<name>`. Only the `core` prefix is accepted in M1. Labels are message keys. A block ID that is not in the M1 catalogue is rejected.
- **Fallback format.** `content.fallback` is the object form of section 4, for example `{"it-CH": ["it", "en"]}`. The kernel reads it as a `StringListMap` option (JSON object in the environment, strict decoder). The chain is explicit and not transitive. The earlier M1 string-rule format (`"it-CH=it,en"`) and its parser are superseded and removed.
- **Error codes.** Codes of `charta/content` start with `content.` (for example `content.slug.conflict`, `content.item.stale`). Message keys are `content.content.error.<rest>`. The rule is enforced by `RepositoryCatalogsTest` ([ADR-021](ADR-021-i18n-catalogs.md) implementation notes).
- **Local API.** Eight operations under `/api/v1` (section 6). The fragment is `packages/content/openapi/content.json`, and the document is `docs/api/openapi.json`, generated. Request bodies are validated with schemas assembled from the module fragments at runtime, then by the use cases. The committed document is not read at runtime. The API is switched off by default by `http.api.unauthenticated_local` (`false`), which answers `403` `http.api_disabled` on every `/api` path. The API no longer reads `docs/api/openapi.json` at runtime (superseded in M1 debt fix E12; see [ADR-009](ADR-009-hosting-profiles-updates.md) implementation notes).
- **Concurrency.** `ETag` is the lock version in quotes, and a new item has `"0"`. `If-Match` is required for revise and delete. Revisions are never updated or deleted. Revision numbers are `max + 1` and are not reused.
- **Pagination.** `limit` 1 to 100, default 20. Items are ordered by UUIDv7 ID. Revisions are ordered by number, and their cursor is the number, not the ID.
- **CLI.** Commands `content:type:list`, `content:list`, `content:show`, `content:create`, `content:revise` and `content:delete`, with the exit codes of [ADR-022](ADR-022-http-cli-entrypoints.md). The `content:*` commands except `content:type:list` need a configured database (exit 78).
- **Not in M1.** No author is stored (`author_id` stays null until M2). `published_revision_id` is always null. Preview and the publishing workflow are not implemented. `FallbackResolver` exists, but no read operation uses it yet.
- **Known limits.** The item list has no titles. Content type labels are message keys, not localized text. The revision list has no `ETag`. `If-None-Match` and 304 responses are not implemented. The database does not enforce the lowercase or NFC rule of slugs, locale syntax or the revision pointers `current_revision_id` and `published_revision_id`; the application owns these invariants.
