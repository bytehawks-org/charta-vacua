# ADR-002: Project license

- **Status:** Accepted (partial)
- **Date:** 2026-12-13
- **Requirements:** R06

## Context

Charta Vacua is open source and expects contributions from the community and an ecosystem of third-party extensions.

## Decision

- The project uses the **Apache License 2.0** (SPDX: `Apache-2.0`). The repository ships the official `LICENSE` text.
- A `NOTICE` file is added when a dependency or contribution requires one.
- Dependency licenses are reviewed before adoption (see ADR-008 and the dependency policy in `AGENTS.md`).
- Independent plugins and themes are not required to use Apache-2.0.

## Consequences

- Contributions are accepted under Apache-2.0 terms.
- Copyleft dependencies (for example LGPL, MPL or AGPL) need an explicit review of their compatibility with the distribution model.

## Open points

- Contribution sign-off: Developer Certificate of Origin (DCO) is proposed in `CONTRIBUTING.md`. A CLA is not proposed.
- Project governance (maintainers, decision process, trademark use of the name).
