# ADR-014: Frontends, rendering and Full Site Visual Editor

- **Status:** Accepted (partial)
- **Date:** 2026-12-13
- **Requirements:** R05

## Context

The drafts proposed three presentation paths: a React SPA for administration (Studio), a Next.js public frontend, and a classic PHP renderer, with semantic parity between all renderers. They also proposed a WPBakery/Divi-class Full Site Visual Editor (FSVE) in M4. Parity between renderers in two languages doubles the cost of every block.

## Decision

### Native architecture

- **Backend:** PHP, API-first (REST + OpenAPI, ADR-010).
- **Frontends:** Next.js with Tailwind CSS for both the **public website** and the **administration** (Studio). They are separate Next.js applications, or one application with separate route groups, to be decided in M4.
- **Classic PHP renderer:** supported for theme developers who want a WordPress-like approach (PHP templates). It uses the same application services as the API, without internal HTTP calls.

### Canonical rendering

- The canonical content document (ADR-006) is the source of truth. HTML, CSS and JS are derived artifacts.
- Parity is **semantic**, not byte-identical. A conformance fixture suite defines the expected structure for each core block. The Next.js frontend is the reference. The classic renderer must pass the same fixtures for core blocks.
- A block ships a schema, a migration path, and renderers for the frontends it supports. A block without a classic renderer is declared as such, and it falls back to a documented placeholder.

### Deployment

- The backend and the classic renderer run without Node.js.
- A native deployment with the Next.js frontends needs Node.js where server rendering is used. The admin application **should** also build as a static export, so that PHP-only hosting can serve it. This is to be validated in M4.
- No editor runtime is loaded on public pages.

### Block editor library

- **Tiptap** (MIT core, built on ProseMirror, also MIT) is the block editor library of Studio (maintainer decision, 2026-12-13). Only the MIT-licensed packages are used. Tiptap Pro extensions and the hosted collaboration service are commercial and are not dependencies of the project.
- The stored format stays the canonical document (ADR-006). A mapping between the Tiptap schema and the canonical document is tested with round-trip fixtures, so that the editor can be replaced without a data migration.

### Full Site Visual Editor

- **Moved to the post-1.0 roadmap.** Before 1.0, Studio provides the structured block editor for content.
- The data model separates content documents, layout documents, design tokens and assets from M1. This keeps the FSVE possible without a schema redesign.

## Open points

- Admin static export feasibility.
- FSVE scope, performance budgets and benchmarks (post-1.0 ADR).
