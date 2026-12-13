# ADR-022: HTTP and CLI entrypoints, error responses (M0)

- **Status:** Accepted
- **Date:** 2026-12-13
- **Requirements:** R01, R09, R14 (acceptance criteria K01, K03, K05 partial)
- **Depends on:** [ADR-020](ADR-020-kernel-contracts-m0.md), [ADR-021](ADR-021-i18n-catalogs.md)

## Context

The kernel boots modules (ADR-020) but has no entrypoint. K01 requires a reproducible HTTP and CLI bootstrap where invalid configuration fails safely. K03 requires a recovery CLI that can disable a component before the normal boot. The Kernel specification §6 asks for minimal PSR-7/15/17 components, simple routing, no rewritten HTTP parsers, external errors without stack traces, a stable code and a localized message. Choosing an HTTP message library is a significant runtime dependency (AGENTS.md §5).

## Decision

### 1. Composition root and configuration

- `bootstrap/application.php` is the only composition root. It loads the configuration, boots the kernel and returns the booted application to `public/index.php` and `bin/charta`.
- The kernel configuration schema (ADR-020 config component) defines in M0: `kernel.state_dir` (default `var/state`), `kernel.marker_ttl` (default 60), `i18n.default_locale`, `i18n.supported_locales`, `http.max_body_bytes` (default 1 MiB). File: `config/charta.json`, optional; environment overrides `CHARTA_<SECTION>__<KEY>`.
- Invalid configuration: HTTP answers 503 with a fixed minimal body; the CLI prints the violation codes and keys and exits with code 78 (`EX_CONFIG`). Values never appear.

### 2. HTTP stack

- **PSR-7/PSR-17:** `nyholm/psr7` 1.8.3 and `nyholm/psr7-server` 1.1.0 (MIT; small, no runtime dependencies besides the PSR interfaces).
- **PSR-15:** `psr/http-server-handler` and `psr/http-server-middleware` 1.0.2 (MIT, interfaces).
- **Pipeline:** an own middleware dispatcher (about 50 lines). M0 order, outermost first: correlation ID → locale negotiation → error mapping → body size limit → routing → dispatch. Correlation and locale run outside error mapping so that every problem response carries both; they cannot fail. (Order clarified during implementation, 2026-12-13.) Slots for authentication, CSRF and authorization are reserved for M2 and documented, not stubbed.
- **Router:** own, explicit. A route declares method, path template in OpenAPI syntax (`/api/v1/content/{id}`), an `operationId`, the owner module and a handler service ID. Matching is by exact segments and `{name}` parameters; no regular expressions from route definitions. Modules contribute routes through the registry `http.routes`, so routes of Disabled, Failed or Incompatible modules never exist (K03). Duplicate (method, path) pairs and duplicate `operationId`s are rejected at registration. The same route data will feed the OpenAPI generation (ADR-010), so path syntax is OpenAPI syntax from day one.
- **Emitter:** own (status line, headers, body stream), about 40 lines.
- **Request context:** a typed, request-scoped `RequestContext` (correlation ID, locale, principal `null` until M2), available as a request attribute and as a request-scoped service.
- **Correlation ID:** an incoming `X-Request-Id` is accepted only if it matches `^[A-Za-z0-9-]{8,64}$`; otherwise a new random ID. Echoed in the response.

### 3. Error responses

- RFC 9457 `application/problem+json`: `type` (`about:blank` in M0), `title` (localized, from the key derived from the code, ADR-021 revision 2), `status`, `code` (stable, untranslated), `correlationId`. Optional `errors` list for validation problems with codes and field names, never submitted values.
- No stack traces, exception messages, file paths, SQL or configuration values in any response. An unhandled `\Throwable` becomes 500 `http.internal_error`.
- 404 `http.not_found`, 405 `http.method_not_allowed` (with `Allow`), 413 `http.payload_too_large`, 503 `kernel.unavailable`.
- A core boot failure (`kernel.lifecycle.core_failed`) or invalid configuration answers 503 with a fixed English body and the code only, because the translator may not be available. It reveals no component ID.

### 4. Health endpoints

- `GET /healthz`: liveness. 200 when PHP can execute the front controller. No kernel boot, no database, no external service.
- `GET /readyz`: readiness. 200 when the kernel booted and the state store is readable; 503 otherwise, with no details. Database checks join in M1.
- They are plain routes of `charta/core`, outside `/api/v1`. They enter the generated OpenAPI document when the pipeline exists (next epic).

### 5. CLI

- `bin/charta <command> [arguments] [--options]`, own minimal dispatcher. Commands are services contributed through the registry `cli.commands`; each declares its name, arguments, options and a help key.
- Exit codes: 0 success, 1 failure, 2 usage error, 78 configuration error.
- Output text comes from catalogs (ADR-021) in the locale from `CHARTA_LOCALE` or `LC_MESSAGES`, falling back to the default locale. Error codes are printed untranslated next to the message.
- **Recovery commands** (`component:list`, `component:disable <id>`, `component:enable <id>`, `component:install <id>`) do not boot non-core modules. They work on the state store and manifests directly, so they work when a module breaks the boot (K03). They refuse to change core modules.
- State changes from the CLI use a compare-and-set on the state store port (`save(record, expectedState)`), closing the last-write-wins gap found in E03.

### 6. Local runtime

A `web` service in `compose.yaml` runs `php -S 0.0.0.0:8080 -t public` in the PHP 8.5 image for local smoke tests only. The production server profile (PHP-FPM, FrankenPHP or other) belongs to ADR-009.

## Alternatives

- **laminas-diactoros 3.10 + laminas-httphandlerrunner** (BSD-3). Pro: server request creation and emitter in one family, well maintained. Con: larger surface than needed. Close second; switching later is cheap because code depends on PSR interfaces only.
- **nikic/fast-route 1.3.1** (BSD-3) for routing. Pro: fast, proven. Con: its placeholder syntax differs from OpenAPI, and 2.0 is still beta. Revisit if route counts make matching measurable.
- **symfony/console 8.2** (MIT) for the CLI. Pro: mature, rich features. Con: pulls `symfony/string`, polyfills and `symfony/service-contracts`; its application object wants to own command loading, which competes with the registry. Rejected for M0.

## Consequences

- Runtime dependencies: `nyholm/psr7`, `nyholm/psr7-server`, `psr/http-message`, `psr/http-factory`, `psr/http-server-handler`, `psr/http-server-middleware` (all MIT).
- New repository paths: `bootstrap/`, `public/`, `bin/`, `config/` (example file only, no secrets), `packages/http/src/`, `packages/cli/src/` (or under the kernel package; decided in the task).

## Threat notes

- Front controller is the only PHP file under `public/`.
- Body size limit before parsing; no automatic parsing of unknown content types.
- Recovery CLI needs shell access to the host, which equals administrative trust; it is not reachable over HTTP.
- `/readyz` and error bodies reveal no configuration, component list or version.

## Tests

Pipeline order; correlation ID acceptance and rejection; body limit; routing (match, 404, 405 with `Allow`, parameters, duplicates rejected); routes of a failed module absent; problem+json shape and localization; no exception message in any response (tested with a throwing handler); 503 on invalid configuration and on core failure; `/healthz` and `/readyz`; CLI exit codes, recovery commands with a module that breaks the boot, compare-and-set conflict; an end-to-end smoke test against the `php -S` server in the container.

## Implementation notes (2026-12-13)

Details settled during implementation, within this decision:

- The CLI locale also falls back to `LC_ALL` and `LANG` after `CHARTA_LOCALE` and `LC_MESSAGES`.
- The compare-and-set API is `ComponentStateStore::compareAndSave(record, ?expectedState)`; `save()` is unchanged.
- The fixed 503 body uses the code `kernel.unavailable` for every boot failure, so it never tells an anonymous client which component failed. The CLI, an administrative channel, prints the real code.
- Duplicate routes are detected by method and template shape (`/a/{id}` equals `/a/{name}`).
- The local `web` service runs with `-d expose_php=0`.
- `/healthz` is answered before the boot for `GET` and `HEAD` only; other methods go through the normal pipeline.

## Maintainer approval

Approved by the maintainer on 2026-12-13.
