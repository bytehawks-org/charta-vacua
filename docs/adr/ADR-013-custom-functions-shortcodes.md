# ADR-013: Custom functions and shortcodes

- **Status:** Accepted (partial)
- **Date:** 2026-12-13
- **Requirements:** R03, R04

## Decision

### Custom functions

- Local adaptations similar to WordPress `functions.php`, independent of the active theme.
- Location `extensions/custom/` with a JSON manifest, PSR-4 sources and an explicit entrypoint class. The same registry and lifecycle as other extensions (ADR-003), not a separate system.
- Loading is opt-in and ordered. The CLI can disable it before the normal boot.

### Shortcodes

- A shortcode works as in WordPress: an inline snippet written in text content, which is expanded at render time by registered code. It behaves like a macro. Example (syntax to be confirmed by RFC): `[cv:gallery id="..."]`, `[custom:notice type="info"]...[/custom:notice]`.
- Shortcodes live **inside the text of content blocks**. A block is a structural unit of the canonical document (ADR-006). A shortcode is an inline macro inside a text field. A block can contain shortcodes. A shortcode cannot create blocks.
- The source text is the canonical data. Expansion happens only at render time. The stored text is never replaced by the expansion.
- One registry: names reserved for the core (`cv:`), namespaces for extensions. Collisions are rejected.
- Handlers are OOP classes registered explicitly. Attributes are typed and validated against a schema. The handler receives a rendering context (locale, principal, preview or publish).
- The parser is deterministic, with limits on depth, count and input size. Recursive regex is forbidden. Arbitrary PHP execution and class dispatch chosen by content are forbidden.
- An unknown or disabled shortcode is kept as source text. It renders as nothing on public output and as a visible marker in preview.
- Output is escaped or sanitized HTML for classic rendering, and a structured representation for headless clients.

## Open points

- Exact syntax, escaping rules and nesting rules (RFC).
- Cache rules for shortcode output.
