# Bundled schemas for the OpenAPI pipeline

Offline copies of the schemas that validate the generated document (ADR-010 revision 2). All files were downloaded on 2026-12-13 and are verified by SHA-256 at run time (`ChartaVacua\OpenApi\SchemaStore`); a changed or missing file stops the generator.

| File | Source | SHA-256 |
| --- | --- | --- |
| `oas/schema-2025-09-15.json` | https://spec.openapis.org/oas/3.1/schema/2025-09-15 | `d0a3955182364c7b5fdebfd0583ecad259a870b4a2fe86a1b0fe8785f8224fed` |
| `oas/dialect-2024-11-10.json` | https://spec.openapis.org/oas/3.1/dialect/2024-11-10 | `647f32dfff64949d5020a28ecd1af4ffeffb1e9c695f861a52255a8004e07460` |
| `oas/meta-2024-11-10.json` | https://spec.openapis.org/oas/3.1/meta/2024-11-10 | `80706a9a404affedbf84ac4dc1328c9ce0d2a00804cdfc4d95c0ddd0053121dd` |
| `json-schema-2020-12/schema.json` | https://json-schema.org/draft/2020-12/schema | `41da76f5afb7ce062d248f762463a92f7ca47e4e0f905b224ba6afeef91ded0f` |
| `json-schema-2020-12/meta-core.json` | https://json-schema.org/draft/2020-12/meta/core | `21f79d143fab1f180245c331e5657057045b36794d41fe151e6e4fed65035299` |
| `json-schema-2020-12/meta-applicator.json` | https://json-schema.org/draft/2020-12/meta/applicator | `bf273b26f9f735b93ece78f2b61b36676e1d122ce78ab37ad5a2e45dfa1ca2b1` |
| `json-schema-2020-12/meta-unevaluated.json` | https://json-schema.org/draft/2020-12/meta/unevaluated | `fc99f32188da41689a9382af174dd42e8b255e4374965c157b8286556b4ab2bc` |
| `json-schema-2020-12/meta-validation.json` | https://json-schema.org/draft/2020-12/meta/validation | `e921c5b79264d3689af01c1af1ffdf692e09f1c45df90a0f08eb7288c9acdeab` |
| `json-schema-2020-12/meta-meta-data.json` | https://json-schema.org/draft/2020-12/meta/meta-data | `c664d438a84d58889c8edecd248ce2f945a4bc0e3b087323b11303dc136abfbe` |
| `json-schema-2020-12/meta-format-annotation.json` | https://json-schema.org/draft/2020-12/meta/format-annotation | `5c79404f831dd905c0f40fefac7c6f3e51bf3729b4a876a5c2020178d97f3bcc` |
| `json-schema-2020-12/meta-content.json` | https://json-schema.org/draft/2020-12/meta/content | `a10456605b2b5bb12a1b4dcfc0300f02f54d3e8bb3646bed7724583866627682` |
| `fragment.schema.json` | written for this project (fragment envelope version 1) | not pinned |

License: the OpenAPI schemas are published by the OpenAPI Initiative under Apache-2.0. The JSON Schema meta-schemas are published by the JSON Schema organization (BSD-3-Clause or AFL-3.0 dual license, see https://github.com/json-schema-org/json-schema-spec). The latest OpenAPI 3.1 patch is 3.1.2; the generator writes `openapi: "3.1.2"`.

## Two-pass validation

The official `schema-base` variant needs `$dynamicRef: "#meta"` with a `$dynamicAnchor` inside `$defs`. The validator opis/json-schema finds a dynamic anchor only at the root of a resource, so it cannot evaluate `schema-base`. The pipeline therefore does this, and `schema-base` is not stored:

1. Pass 1 (structure): the official `schema`, loaded in memory with each `{"$dynamicRef": "#meta"}` replaced by `{"$ref": "#/$defs/schema"}`. The file on disk stays unchanged. Schema Objects stay open in this pass.
2. Pass 2 (Schema Objects): each top-level Schema Object of the document is validated against the official dialect (`dialect/2024-11-10`, which loads `meta/2024-11-10` and the JSON Schema 2020-12 meta-schemas). `jsonSchemaDialect` and any `$schema` keyword must equal the OAS dialect.

opis does not bundle the JSON Schema 2020-12 meta-schemas, so they are stored here too.
