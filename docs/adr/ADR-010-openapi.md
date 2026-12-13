# ADR-010: OpenAPI contract and Swagger UI

- **Status:** Accepted (partial)
- **Date:** 2026-12-13
- **Requirements:** R01

## Context

Foundation v0.2 said two things: `docs/api/openapi.yaml` is the contract, and modules contribute fragments that CI assembles. It did not say which one is the source.

## Decision

- **The OpenAPI document is generated.** Each module owns OpenAPI fragments next to its HTTP code. A build step assembles and validates them into one document.
- `docs/api/openapi.yaml` is the generated artifact, committed to the repository so that changes show in reviews. CI regenerates it and fails when the committed file differs.
- CI checks the routes, schemas, security declarations and observed responses against the generated document. CI also detects breaking changes against the last released document.
- A REST API is versioned under `/api/v1`. Swagger UI and the machine-readable document are served under paths to be confirmed, with access defined by policy. Swagger UI grants no privileges.
- No public route exists without a documented operation.

## Open points

- OpenAPI version (3.1 or 3.2) after a review of tool support.
- Fragment format (YAML or JSON files, or PHP attributes) and the assembly tool.
- Exact paths for Swagger UI and the document, and the deprecation policy.
