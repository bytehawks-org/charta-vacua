# ADR-010: OpenAPI contract and Swagger UI

- **Status:** Accepted (partial); revision 2 accepted 2026-12-13
- **Date:** 2026-12-13
- **Requirements:** R01

## Context

Foundation v0.2 said two things: `docs/api/openapi.yaml` is the contract, and modules contribute fragments that CI assembles. It did not say which one is the source. Revision 1 decided that the document is generated and left three points open: the OpenAPI version, the fragment format and the serving paths. M0 needs the generation pipeline (Foundation §12), so revision 2 closes those points.

## Decision

### Revision 1 (Accepted)

- **The OpenAPI document is generated.** Each module owns OpenAPI fragments next to its HTTP code. A build step assembles and validates them into one document.
- The generated document is committed to the repository so that changes show in reviews. CI regenerates it and fails when the committed file differs.
- CI checks the routes, schemas, security declarations and observed responses against the generated document. CI also detects breaking changes against the last released document.
- A REST API is versioned under `/api/v1`. Swagger UI grants no privileges.
- No public route exists without a documented operation.

### Revision 2 (Accepted)

#### Version

The document uses **OpenAPI 3.1** (`openapi: "3.1.x"`, the latest 3.1 patch release whose JSON Schema is published at `spec.openapis.org`; the implementation notes record it). Schema Objects use the OpenAPI 3.1 default dialect (JSON Schema draft 2020-12).

OpenAPI 3.2.0 was not chosen. Swagger UI supports 3.2 from 5.32.0 (February 2026), but Swagger itself lists open gaps, and validators and generators lag behind. A move to 3.2 is mostly additive and needs a revision of this ADR.

#### Fragments

- A module keeps its fragments in `openapi/*.json` in its module root, the directory of its `module.json`. Fragments are strict JSON and are read with the strict decoder (ADR-019). There is no YAML.
- A fragment has this envelope:

  ```json
  {
    "fragment": 1,
    "owner": "charta/core",
    "tags": [],
    "paths": {},
    "components": {}
  }
  ```

  `owner` must equal the module ID of the manifest in the same module root. `paths` holds OpenAPI Path Item Objects. `components` may hold `schemas`, `responses`, `parameters`, `requestBodies`, `headers` and `examples`. `securitySchemes` is reserved for `charta/core` (M2). Unknown top-level keys are rejected.
- The generator owns `openapi`, `info`, `jsonSchemaDialect` and the order of keys. `info.version` is the version of the `charta/core` manifest. `info.license` is `Apache-2.0`. Fragments cannot set these fields.
- **Uniqueness.** A path and method pair, an `operationId`, a tag name and a component name each exist once in the assembled document. A collision is an error that names both owners. There is no override and no merge of two definitions.
- **References.** A fragment may reference its own components and those of `charta/core`, for example the shared problem schema. Any other cross-owner reference is an error. Every `$ref` must resolve inside the assembled document. External references are rejected.
- **Errors.** Every operation declares a `default` response that references the core problem response (`application/problem+json`, RFC 9457, ADR-022). The pipeline middleware can answer any route with 4xx or 5xx, so the document must declare it.
- **Operations without a route.** An operation that the application answers before routing (for example `/healthz`, ADR-022) carries `x-charta-preboot: true`. Only `charta/core` may set it.

#### Generated document

- The output is **`docs/api/openapi.json`**, not `openapi.yaml`: everything else in the project is strict JSON, and YAML output would need a YAML dependency. JSON is a subset of YAML 1.2, so YAML tools read the file. Pretty-printed, UTF-8, unescaped slashes and Unicode, paths and component names sorted, a final newline. The output is byte-identical for identical inputs.
- The repository document covers the modules of the core distribution (`packages/*`). A deployment document that adds installed extensions is served at runtime from M2.
- `bin/charta openapi:generate` writes the document. It reads manifests with the discovery rules of the recovery commands, and it does not boot modules or need configuration.

#### Validation

The pipeline fails on the first failing check:

1. Each fragment is checked against a fragment JSON Schema kept in the repository.
2. The assembled document is checked against the official OpenAPI 3.1 JSON Schema (the `schema-base` variant, which also checks Schema Objects). That schema is stored in the repository, with its source URL and SHA-256, so that tests need no network access.
3. **Route coverage.** A test boots the kernel with all core modules. The set of routes in `http.routes` must equal the set of operations without `x-charta-preboot`. Both sets compare method, path template, `operationId` and owner.
4. **Observed responses.** Contract tests send in-process requests to documented operations. The status, the content type and the body must match the documented response schema.
5. **Freshness.** A test regenerates the document in memory and compares it byte for byte with `docs/api/openapi.json`.

The validator is **`opis/json-schema`** (Apache-2.0, draft 2020-12; transitive `opis/string` and `opis/uri`, both Apache-2.0). It is a runtime dependency, because M2 will reuse it for the served document and for request validation. The alternative was structural checks written in the project. They were rejected, because the coverage would be partial and the project would have to maintain the code.

#### Serving and Swagger UI (decided now, implemented in M2)

- The machine-readable document is served at `/api/openapi.json`, and Swagger UI at `/api/docs`. Swagger UI uses vendored `swagger-ui-dist` assets (Apache-2.0) and no CDN.
- Access is denied by default and needs the permission `api.docs.read` (ADR-007). A configuration flag can make both public. Swagger UI never stores tokens and never calls an operation automatically.
- In M0, "Swagger compatibility" means that the document validates as OpenAPI 3.1 and uses no feature beyond 3.1. The M0 pipeline does not render the document in Swagger UI, because there is no Node.js or browser in the verification matrix.

#### Deprecation

An operation is first marked `deprecated: true`. Before 1.0, it stays for at least one minor release before removal. After 1.0, removal needs a new major API version (`/api/v2`). The breaking-change check starts with the first tagged release, which is the first released document to compare against.

## Consequences

- AGENTS.md GR-009, the Foundation and the kernel specification name `docs/api/openapi.json`.
- Adding a route means adding its documented operation in the same change, or the route coverage test fails.
- One new runtime dependency (`opis/json-schema`), described above.

## Security and portability implications

- The document is public in the repository. It never contains secrets, real hosts or personal data in examples (synthetic values only).
- Fragments are data. The generator never executes module code.
- The size of each fragment and the number of fragments are limited, so that a broken module cannot exhaust memory during generation.

## Tests

Fragment envelope and ownership errors, every collision kind, forbidden cross-owner references, unresolved and external `$ref`, the official-schema validation (one valid and one invalid document), route coverage in both directions, observed responses for `/healthz`, `/readyz` and a 404 problem response, and byte-identical regeneration.

## Open points

- Breaking-change detection tool and rules (from the first tagged release).
- Disk cache of the deployment document, keyed by fragment hashes. Not done in M2: the document is built once per process (see the revision note below).

## Revision note (2026-12-18, M2)

- **Permission name.** The permission is `core.api_docs.read`, not `api.docs.read` as written in the Serving section above. The ADR-026 registry requires the first segment of a permission to equal the owner module (`charta/core` gives `core.`). The Serving section keeps the original text.
- **Flag.** `http.api_docs.public` (bool, default `false`, env `CHARTA_HTTP__API_DOCS__PUBLIC`). When `true`, the five docs paths need no authentication. A valid session or token is still accepted.
- **Served document.** `/api/openapi.json` serves the core document plus the fragments of the active extensions. A fragment that fails (invalid envelope, owner mismatch, collision with core or with another extension, forbidden or unresolved `$ref`, or failed schema validation) is excluded and logged as `charta.openapi fragment rejected component=<id> code=<code>`. The other fragments stay. A core fragment error still fails. The repository file `docs/api/openapi.json` covers core only.
- **Grants.** Identity migration `0007` grants `core.api_docs.read` to `admin`. No other built-in role has it.
- **Status.** Serving, Swagger UI and the deployment document are implemented in M2. The disk cache and its invalidation remain open (Open points).

## Implementation notes (M0)

These notes record what the M0 code does. They do not change the decision above.

- **OpenAPI version.** The generator writes `openapi: "3.1.2"`, the latest 3.1 patch published on 2026-12-13.
- **Official schema.** The validated schema is the OAS 3.1 `schema` 2025-09-15 (`https://spec.openapis.org/oas/3.1/schema/2025-09-15`, SHA-256 `d0a3955182364c7b5fdebfd0583ecad259a870b4a2fe86a1b0fe8785f8224fed`), with its dialect and meta-schemas. The files are in `packages/openapi/resources/` and their hashes are checked at run time (`SchemaStore`). The `schema-base` variant named in the Validation section is not vendored (see the deviation below).
- **Validator.** `opis/json-schema` 2.6.3, with `opis/string` 2.2.0 and `opis/uri` 1.2.0 (all Apache-2.0). The parser runs with defaults disabled, because opis otherwise writes `default` values into the instance, which breaks `unevaluatedProperties`.
- **Two-pass validation (maintainer decision, 2026-12-13).** opis 2.6.3 resolves `$dynamicAnchor` only at the root of a resource. In the official `schema`, the anchor is inside `$defs`, so `$dynamicRef: "#meta"` resolves to the whole document schema and every Schema Object fails. The validator therefore works in two passes:
  1. **Structure.** The official `schema` is validated after an in-memory change: each `{"$dynamicRef": "#meta"}` becomes `{"$ref": "#/$defs/schema"}`. The vendored file is not changed.
  2. **Schema Objects.** Each Schema Object is validated against the OAS dialect meta-schema, which recurses into nested schemas. The locations are `components.schemas`, parameters (`components.parameters` and `parameters[].schema`), headers, every `content` media type schema, and `components.requestBodies` and `components.responses`. `jsonSchemaDialect` must equal the OAS dialect, and a `$schema` inside a Schema Object must match it too.
- **Deviation.** The Validation section names the `schema-base` variant. The M0 code uses the two-pass method above instead, because `schema-base` cannot be evaluated by opis 2.6.3. The tests cover the known cases in both passes, with the JSON pointer of the failing schema.
- **Limits.** Pass 2 does not check callbacks or webhooks, which the generator does not emit. Only local references (`#/components/<section>/<name>`) are resolved; `$dynamicRef` and `discriminator.mapping` are not checked.
- **Fragment limits.** A fragment file is at most 256 KiB and a module has at most 64 fragment files.
- **Serving.** Not implemented in M0. The document is served at `/api/openapi.json` and Swagger UI at `/api/docs`, implemented in M2 (see the revision note).
