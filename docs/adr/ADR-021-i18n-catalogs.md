# ADR-021: Interface message catalogs (M0)

- **Status:** Accepted; revision 2 accepted 2026-12-13 (key convention)
- **Date:** 2026-12-13
- **Requirements:** R14 (acceptance criterion K07)
- **Refines:** [ADR-015](ADR-015-i18n.md) open point "final key naming convention"; amends [ADR-020](ADR-020-kernel-contracts-m0.md) §1 (error codes gain an owner)

## Context

ADR-015 makes interface localization a foundation: strict UTF-8 JSON catalogs, one namespace per owner, BCP 47 locales with explicit fallback, ICU MessageFormat through `ext-intl`, validated placeholders, stable untranslated error codes with localized messages. It leaves the key convention, the file layout and the link between error codes and messages open. M0 must deliver the catalog loader and validator (Foundation §12) before the HTTP and CLI entrypoints, because both show user-visible messages.

## Decision

### 1. Namespaces and keys

- The namespace of a message is its **owner module ID** (`charta/core`, `acme/blog`). A message is addressed by the pair (owner, key). Keys are local to the owner, so two owners never collide and a module cannot define or replace messages of another owner.
- Key syntax and the link between error codes and keys: see **Revision 2** below. It replaces the original rules (free dotted keys, error keys `error.<code>`).
- `ErrorCode` gains `public function owner(): string`. Every error enum returns its module ID (kernel codes return `charta/core`). This is a small change to the ADR-020 contract, done before anything outside the kernel implements it.

### 2. Catalog files

```text
<module root>/locales/en.json
<module root>/locales/it.json
<module root>/locales/pt-BR.json
```

```json
{
  "catalog": 1,
  "locale": "it",
  "messages": {
    "core.http.error.not_found": "Risorsa non trovata.",
    "core.cli.info.component_changed": "Il componente {id} ora è {state}."
  }
}
```

- Parsed with `StrictJsonDecoder` (ADR-019): duplicate keys, invalid UTF-8 and BOM are rejected. Unknown top-level keys are rejected. Flat `messages` map only; values are strings.
- The file name equals the `locale` field. Locales are BCP 47 tags in canonical case (`pt-BR`, `zh-Hant-TW`), checked with `ext-intl`.
- **`en` is the source locale** and is mandatory for every owner. Other locales may miss keys (they fall back) but may not add keys that `en` does not define.
- Core modules declare their catalog directory in the composition root. Non-core modules contribute it through the registry (`contribute('i18n.catalogs', 'default', <path>)`), so catalogs of Disabled, Failed or Incompatible modules are never loaded (ADR-003). The path must be inside the module root.

### 3. Messages, placeholders, plurals

- Values are ICU MessageFormat patterns, formatted with `MessageFormatter` (`ext-intl`). Plurals and selects use ICU syntax (`{count, plural, one {# item} other {# items}}`).
- Placeholders are named (`{id}`), never positional.
- **Validation** (the CI check, run as a PHPUnit test over every catalog in the repository): each pattern compiles with `MessageFormatter`; each translation uses exactly the argument names of the `en` pattern; no extra keys; key syntax; locale tag. A small parser extracts argument names, because `MessageFormatter` does not expose them.
- The translator returns plain text. Escaping is the caller's job and depends on the output context (HTML, JSON, terminal).

### 4. Locale resolution and fallback

- Configuration: `i18n.default_locale` (default `en`) and `i18n.supported_locales` (default `["en"]`).
- Chain for a requested locale: the tag, then the tag truncated subtag by subtag (`pt-BR` → `pt`), then the default locale, then `en`. Duplicates are removed. The chain is explicit and tested.
- HTTP negotiation from `Accept-Language` uses `Locale::lookup()` against the supported locales. The resolved locale goes into the request context (ADR-022).
- A key missing from the whole chain returns the key itself and is reported through a hook (log in M0 when logging exists). It never throws in production rendering; the validator test prevents it in the repository.
- Text direction (`ltr`/`rtl`) comes from the locale's script, with likely scripts for languages written right to left (Arabic, Hebrew, Persian, Urdu and others); tested.

### 5. Out of scope for M0

- Authorized overrides of messages (ADR-015): stored separately, later milestone.
- A compiled catalog cache (PHP arrays for OPcache). M0 loads one (owner, locale) catalog lazily on first use, per request. A cache comes when a benchmark shows the need.
- Content translation (M1).

### Revision 2: key convention (maintainer decision, 2026-12-13)

Every key has exactly four segments:

```text
<module>.<component>.<kind>.<id>
```

- Each segment matches `[a-z0-9_]+`. The whole key is at most 128 bytes.
- **`<module>`** is the name part of the owner module or theme ID, with `-` replaced by `_`: `charta/core` → `core`, `acme/blog-tools` → `blog_tools`. The validator rejects a key whose first segment does not match its owner. The namespace is still the owner ID (§1), so two vendors with the same name part never collide. The prefix makes a key readable and searchable on its own.
- **`<component>`** is the part of the module that shows the message: a subsystem, class family or function (`kernel`, `http`, `cli`, `i18n`, `openapi`, `editor`).
- **`<kind>`** is the severity: `info`, `warning` or `error`. Text without a severity (labels, buttons, titles, help text) uses `label`.
- **`<id>`** names the message.

Error codes do not change. They are stable API values (the problem+json `code`, ADR-022). The message key of a code is derived from it: the first segment of the code is the component, and the other segments, joined with `_`, are the ID. The kind is always `error`.

| Code (owner `charta/core`) | Message key |
| --- | --- |
| `kernel.state.corrupt` | `core.kernel.error.state_corrupt` |
| `http.not_found` | `core.http.error.not_found` |
| `cli.usage.unknown_command` | `core.cli.error.usage_unknown_command` |

Examples of other keys: `core.cli.label.component_enable_summary`, `core.cli.info.component_changed`, `core.cli.info.openapi_written`.

The validator also rejects two error codes of one owner that derive the same key.

## Alternatives

- **Global keys with an owner prefix** (`acme.blog.title`). Pro: one flat lookup. Con: prefix rules for core and non-core modules collide easily (`charta/content` vs vendor `content`), and the prefix must be repeated in every key. Rejected.
- **Gettext PO/MO** or **Symfony Translation**. ADR-015 rejects PO as the native format; Symfony Translation adds a component tree for features (loaders, dumpers) that M0 does not need.

## Consequences

- No new dependency: `ext-intl` and the existing strict JSON decoder are enough.
- Every user-visible string of the kernel, HTTP and CLI goes through a catalog from the first commit.
- Error enums need one extra method.

## Tests

Key syntax (four segments, owner prefix, kind values) and locale syntax; derived error keys and their collisions; strict parsing failures; source locale missing; extra key; placeholder mismatch; invalid ICU pattern; plural output for `en`, `it`, `ar` and `pl`; fallback chain; `Accept-Language` negotiation; missing key; direction for `ar`, `he`, `fa`, `en`; catalogs of a failed module not loaded.

## Maintainer approval

Approved by the maintainer on 2026-12-13.

## Implementation notes (M1)

- **Error code prefix.** An error code of an owner other than `charta/core` must start with the owner's module segment, for example `content.` for `charta/content`. Problem responses carry only the code, without the owner, so the prefix keeps codes unique across modules. `RepositoryCatalogsTest` enforces this rule for every non-core error enum.
- **Derived keys.** The message key of an error code is `<owner>.<first segment>.error.<rest>`, where `<rest>` is the remaining segments joined with `_`. For example, `content.slug.conflict` has the key `content.content.error.slug_conflict`, as `http.not_found` has `core.http.error.not_found`.
