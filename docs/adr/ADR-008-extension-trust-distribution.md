# ADR-008: Extension trust model, packaging and distribution

- **Status:** Accepted (partial)
- **Date:** 2026-12-13
- **Requirements:** R03, R09

## Context

The maintainer wants a WordPress-like experience: an administrator can install, update and remove plugins and themes from the admin UI. The specifications also prefer read-only code in production, and they forbid executable uploads. This ADR reconciles the two.

## Decision

### Trust model

- PHP plugins, executable themes and custom functions run in the same process as the core. They are **trusted code**. The manifest and its declared permissions are not a sandbox.
- Untrusted extensions need a separate process or service and must use authorized APIs only. This is out of scope before 1.0.

### Packaging

- An extension is a directory with a JSON manifest (`extension.json`), PSR-4 sources, migrations, locale catalogs and assets. There is no YAML.
- Composer-based installation is supported for deployments that build the code at deploy time (containers, CI pipelines).

### Installation from the admin UI (WordPress-like)

Installing an extension package is a **privileged code deployment**. It is not a media upload. Media uploads stay non-executable (ADR-016).

Safeguards:

1. Only the permission `extensions.install` allows it. The user must authenticate again, and the operation is written to the audit log.
2. Uploads are size limited. The archive is extracted into a staging directory outside the document root, with path traversal and symlink checks.
3. The manifest is validated without executing code. Dependencies and compatibility are resolved. Integrity is checked against a checksum, and against a signature when the source provides one.
4. Activation is an atomic directory swap. The previous version is kept until the new version boots, and it is restored on failure (ADR-003).
5. A configuration flag disables every code change from the UI (`extensions.ui_install: false`). Immutable deployments set it, for example container images or read-only file systems. The UI then shows the CLI or Composer procedure.
6. No web-based PHP editor exists, and no code is stored as content.

### Remote sources

Installation from a remote catalog is not part of 1.0. A future catalog requires signed packages and a dedicated ADR.

## Consequences

- The application user needs write access to the extensions directory when UI installation is enabled. This is a documented, reduced-protection hosting profile.
- `AGENTS.md` GR-011 is read as follows: no PHP execution from content, shortcodes, media uploads or a web editor. Extension package installation is the controlled exception defined here.

## Open points

- Package archive format and signature scheme.
- Final manifest JSON schema (with ADR-003).
- Update notifications without mandatory telemetry.
