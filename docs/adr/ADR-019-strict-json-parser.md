# ADR-019: Strict JSON parsing with duplicate-key detection

- **Status:** Accepted
- **Date:** 2026-12-13
- **Requirements:** R14 (ADR-015), ADR-003, ADR-008

## Context

Configuration files, extension manifests and locale catalogs are JSON. The project requires duplicate keys to be rejected (ADR-015). PHP's `json_decode` accepts duplicate keys silently and keeps the last value, so it cannot detect them. Writing a JSON parser is non-distinctive work with security risk.

## Options considered

| Option | Pros | Cons |
| --- | --- | --- |
| **`seld/jsonlint` (MIT)** | Pure PHP, no transitive dependencies, maintained by a Composer maintainer and used by Composer itself; detects duplicate keys; reports line numbers | Slower than `json_decode`; acceptable for boot-time files, results can be cached |
| Own minimal parser | No dependency | Non-distinctive work, parsing bugs are security bugs |
| `json_decode` plus a token scan | No dependency | A partial parser in disguise; same risk |

## Decision

- Adopt `seld/jsonlint` as a runtime dependency, wrapped by one project-owned class (`ChartaVacua\Kernel\Json\StrictJsonDecoder`). No other code uses the library directly, so it can be replaced.
- The decoder:
  1. rejects input over a size limit;
  2. rejects invalid UTF-8 and a byte order mark;
  3. parses with `seld/jsonlint` and rejects duplicate keys and syntax errors, with the line number;
  4. decodes with `json_decode` (`JSON_THROW_ON_ERROR`, bounded depth) to produce the value.
- Errors use stable codes (`kernel.json.*`) and never include file content.

## Consequences

- One small runtime dependency, reviewed: MIT license, no transitive runtime dependencies.
- Boot-time JSON (configuration, manifests, catalogs) is parsed twice. A compiled cache can remove this cost later.

## Tests

Duplicate keys at root and nested levels, invalid UTF-8, BOM, size and depth limits, syntax errors with line numbers, valid documents.

## Open points

- Exact library version range, recorded in `composer.lock`.
