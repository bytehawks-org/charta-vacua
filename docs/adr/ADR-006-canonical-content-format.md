# ADR-006: Canonical content document format

- **Status:** Accepted (partial)
- **Date:** 2026-12-13
- **Requirements:** R04, R05, R14

## Context

The Foundation (§6) requires a canonical document format that is versioned, documented and independent of any editor, with HTML as a derived representation. ADR-014 makes this document the source of truth for the Next.js frontends and the classic PHP renderer, and it requires semantic parity through conformance fixtures. ADR-013 places shortcodes inside the text of blocks. M1 stores the first content revisions, so the format must be fixed before the first content migration. A format change after that needs a data migration.

The format must:

- keep content, layout, design tokens and assets separate (R05);
- survive import, export and round-trip without silent loss, including blocks that no installed module knows;
- be validated without executing code, with limits;
- be renderable without React on the server (ADR-014);
- allow an editor library (ProseMirror, Tiptap or another, ADR-014) to be replaced without a data migration.

## Options considered

| Option | Pros | Cons |
| --- | --- | --- |
| **Own JSON block tree with marked text (chosen)** | Editor-independent; validated with JSON Schema; nested blocks; the project controls versioning | Must be specified, documented and mapped to the editor |
| HTML with comment delimiters (WordPress block grammar) | Readable without tools; WordPress-like | Fragile parser; HTML is both data and output, so sanitization and round-trip are harder; attributes are not typed |
| ProseMirror or Tiptap JSON as stored | No mapping layer | Couples stored data to one editor schema; violates "independent of any editor" |
| Portable Text (MIT specification) as is | Documented; spans with marks; no HTML | Flat block list with no native nesting for layout; no per-block versioning; extended anyway |
| Markdown or MDX | Simple and portable | Loses typed structure; MDX executes code |

The chosen format borrows the idea of spans with marks from Portable Text and ProseMirror. It is not tied to either.

## Decision

### Document kinds and envelope

One envelope serves all document kinds:

```json
{
  "format": "charta.content",
  "version": 1,
  "blocks": []
}
```

- `format` is one of `charta.content` (M1), `charta.layout` (defined with the layout model, M4 or later) and `charta.tokens`.
- `version` is the envelope version, an integer. It changes only when the envelope or the text model changes.
- A content document holds content only. Layout, design tokens and assets are separate documents or entities, and a content document never embeds them.
- **Design tokens** use the W3C Design Tokens Community Group format inside the `charta.tokens` envelope. The details are decided with the theme model.

### Blocks

```json
{
  "id": "0193b6d2-7c1e-7a4b-9f1e-2d3c4b5a6f70",
  "type": "core/paragraph",
  "v": 1,
  "attrs": {},
  "text": [ { "t": "Hello " }, { "t": "world", "marks": [ { "type": "core/bold" } ] } ],
  "children": []
}
```

- `id` is a UUID (RFC 9562). It is unique in the document, and it stays the same across revisions of the same content item. Comments, annotations, anchors and the future visual editor refer to it.
- `type` is namespaced as `<owner>/<name>`. `core/` is reserved for the core. An extension uses its owner prefix, as in i18n namespaces (ADR-021). Each type is registered once. A collision is rejected.
- `v` is the version of the block type's schema.
- `attrs` is a JSON object, validated by the JSON Schema (draft 2020-12) of the block type at that version.
- `text` is present when the block type declares inline text. It is a list of spans. A span has `t` (text) and, optionally, `marks`. An inline node replaces `t` with `node`, for example `{"node": "core/hard-break"}`.
- `children` is present when the block type declares child blocks. The type declares which child types it allows.

### Text model

- Text is Unicode, strict UTF-8, and normalized to NFC on save.
- Marks are typed and namespaced (`core/bold`, `core/italic`, `core/code`, `core/link` with `href`, `core/lang` with a BCP 47 tag). Mark attributes are validated by a schema, as block attributes are. The order of marks in a span is normalized.
- Text never holds HTML. `<` in a span is text, and the renderer escapes it.
- **Shortcodes** (ADR-013) are part of the span text. The shortcode source is canonical, and it is expanded only at render time.
- A `core/html` block can hold raw HTML. It is sanitized with an allowlist sanitizer at render time, and storing it needs a permission (ADR-007). The sanitizer library is chosen in M1.

### References

- A block refers to other entities (media, content items, terms) by UUID in `attrs`, for example `{"media": {"id": "<uuid>"}}`. It never refers to them by URL. URLs are resolved at render time.
- A reference to a missing or inaccessible entity renders a placeholder. It never breaks the document. There is no foreign key from content documents to other owners (GR-007, ADR-012).

### Validation and limits

- Documents are read with the strict JSON decoder (ADR-019). Duplicate keys are rejected.
- Validation needs no code execution. It uses the envelope schema, then the schema of each known block type and mark type.
- The default limits can be configured lower, but not higher: document size 2 MiB, 10,000 blocks, nesting depth 32, 1,000 spans per block.

### Unknown blocks and preservation

- A block whose type is not registered (a disabled, quarantined or removed extension) is **kept as is**, including `attrs`, `text` and `children`. Only the envelope rules and the limits apply to it. It renders as nothing on public output and as a visible placeholder in preview, as unknown shortcodes do (ADR-013). Saving the document keeps it.
- The same applies to an unknown mark: its text is kept and the mark is ignored at render time.

### Versioning and migrations

- A block type at version *n* ships deterministic, pure upgrade functions from every earlier version. The functions have no I/O.
- Stored revisions are immutable. An upgrade runs in memory on read. The result is stored only when a new revision is saved, or by an explicit CLI migration that creates new revisions. History is never rewritten.
- An envelope version change ships a migration of the whole document with the same rules.
- A downgrade is not supported.

### Storage, identity and export

- PostgreSQL stores the document in a `jsonb` column of the revision table (M1). `jsonb` does not keep key order or whitespace. That is acceptable, because the canonical form below defines identity. *Portability note:* MySQL and MariaDB `JSON` types (post-1.0) store the same documents. No core invariant depends on a `jsonb` operator.
- The **canonical serialization** is RFC 8785 (JSON Canonicalization Scheme). It is used for checksums, ETags and the comparison of revisions.
- The export format is the document itself, inside a logical export (ADR-004). HTML or Markdown import is a converter. It reports every loss, and it never loses content silently.
- The document has no `locale` field. The locale belongs to the content item (ADR-015). Language changes inside the text use the `core/lang` mark.

### Rendering

- HTML is derived. Renderers escape text by context, validate URLs in marks and attributes (allowlist of schemes), and never emit an attribute from unvalidated input.
- The conformance fixtures (ADR-014) are pairs of a document and the expected semantic structure, kept in the repository. The Next.js renderer and the classic renderer run the same fixtures.

## Consequences

- M1 delivers the envelope and block schemas, the validator, the core block catalogue for the first content types, the upgrade mechanism and the first fixtures.
- The editor (M4) needs a mapping between its own schema and this format. The mapping is tested with round-trip fixtures.
- Extensions register block types with a schema and renderers. Their data stays in the document of the content owner. Extension-owned tables are for data that is not content (GR-006).

## Security and portability implications

- No HTML is stored outside `core/html`. Sanitization happens on output.
- URL schemes in `core/link` and in reference attributes are allowlisted (`https`, `http`, `mailto`, relative). `javascript:` and `data:` are rejected at validation and again at render time.
- Limits protect validation and rendering from oversized input.

## Migration and recovery

Nothing is stored before M1. From M1, a format change follows the versioning rules above. Restoring an older revision restores its stored document, and the document is upgraded on read.

## Tests

Envelope and block schema validation, duplicate keys, every limit, preservation of unknown blocks and marks through load and save, upgrade chains, canonical serialization, NFC normalization, URL scheme rejection, and renderer conformance fixtures (from M1).

## Open points

- The core block catalogue and mark catalogue (M1, starting with paragraph, heading, list, quote, image, code, html).
- The layout document model (`charta.layout`), with the theme model.
- The HTML sanitizer library (M1, after a license and maintenance review).
- Collaborative editing (post-1.0).

## Implementation notes (M1)

Implemented in `packages/content/src/Document` (validator, normalizer, canonical JSON, hash). The M1 subset is the one of ADR-024 section 5. `core/image` and `core/html` are not implemented, and the HTML sanitizer is not chosen yet.

- **Catalogue.** Blocks: `core/paragraph`, `core/heading` (attribute `level`, 2 to 6), `core/list` (`ordered` boolean; children `core/list-item` only), `core/list-item`, `core/quote` (children `core/paragraph`), `core/code` (text, optional `language` matching `[a-z0-9+#-]{1,32}`, no marks). Marks: `core/bold`, `core/italic`, `core/code`, `core/link` (`href`), `core/lang` (`tag`). `core/hard-break` is a node span. Mark attributes sit under `attrs`.
- **Language tag.** `core/lang` takes its `tag` from `ChartaVacua\I18n\LocaleTag`: language, optional script and optional region, canonical case only. BCP 47 variants and extensions are rejected.
- **Links.** Schemes `https`, `http` and `mailto` only. The policy also rejects protocol-relative `//host` references, spaces and backslashes. This is stricter than the text of this ADR.
- **Spans.** A span has `t` or `node`, not both. A span may not repeat a mark type. A repeated type is a violation.
- **Unknown types.** Unknown blocks and marks are kept verbatim. Only the envelope, the limits, the `id` and `type` syntax, the shape of `v` and the uniqueness of nested block IDs are checked. Their result goes to a separate info list, not to the violations.
- **Numbers.** Floats are rejected anywhere in a document, including unknown blocks. Integers outside +/-(2^53-1) are rejected.
- **Limits.** 2 MiB serialized, 10 000 blocks, depth 32, 1 000 spans per block (`DocumentValidator`). Constructor arguments may lower them, never raise them. The validator reports at most 100 violations, then `document.limit.violations`.
- **Violations.** They carry a JSON pointer and a code of `DocumentViolationCode` (for example `document.block.unknown_attribute`). They never carry values.
- **Normalization.** Text is NFC. Marks are sorted by type, then by the canonical JSON of their attributes. Nothing else changes.
- **Hash.** RFC 8785 (JCS) serialization, then SHA-256 in lowercase hex. ECMAScript number formatting is not implemented, because floats are rejected.
- **Empty objects.** A decoded PHP array cannot tell `{}` from `[]`. `DocumentHasher` writes empty `attrs` of known blocks and marks as `{}`. An empty object elsewhere, such as in the attributes of an unknown block, is written as `[]`.
- **Versions.** Only version 1 exists. There is no upgrade chain yet.
