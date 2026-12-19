# Charta Vacua — Threat Model

**Version:** 0.2 draft — 2026-12-19
**Status:** v0.1 accepted (2026-12-13). v0.2 adds the M3 review (media, storage, taxonomy, jobs, outbox, data policy, mail) and is **Proposed**: the M3 controls that rest on [ADR-028](adr/ADR-028-jobs-scheduler-outbox-m3.md) and [ADR-029](adr/ADR-029-storage-port-m3.md) (both Proposed) or on ADRs not drafted yet (media, taxonomy, data policy configuration, mail) bind only when those decisions are accepted. Reviewed again before M5 (extensions) starts.
**Method:** STRIDE per trust boundary, followed by required controls with evidence.

The Foundation (§9) requires a threat model before identity and plugins. This document covers the M0 code as it exists, and the surfaces that M1–M5 add. It is reviewed at the start of every milestone and when a trust boundary changes. Each control has an ID (`TM-nn`) so that tests, ADRs and reviews can refer to it.

## 1. Scope and assumptions

In scope: the backend (kernel, modules, HTTP and CLI entrypoints), the database, file storage, jobs, the extension lifecycle, Studio and the public frontend as API clients, and the release and dependency supply chain.

Assumptions:

- **In-process extensions are trusted code** (ADR-008, `SECURITY.md`). A malicious plugin installed by an administrator is outside the threat model. The model still limits what a **faulty** extension can break (ADR-003).
- The operating system, PHP runtime, web server and PostgreSQL are patched and configured by the operator according to the hosting profile (ADR-009). The shared hosting profile has reduced protection.
- TLS is terminated by the web server or the ingress. The application treats `http` deployments as development only.
- Single-site and single-tenant (R07). Tenant isolation threats are out of scope until ADR-005.

## 2. Assets

| ID | Asset | Why it matters |
| --- | --- | --- |
| A1 | Published and draft content, revisions | Integrity and availability of the publication; drafts are confidential |
| A2 | Accounts, credentials, sessions, SSO links (M2) | Account takeover gives the account's privileges |
| A3 | Role and permission assignments (M2) | Privilege escalation |
| A4 | Personal data of users and subscribers | GDPR obligations (ADR-018) |
| A5 | Configuration and secrets (database credentials, SSO keys) | Full compromise |
| A6 | Code: core, extensions, vendor | Code execution |
| A7 | Component state, boot markers, migrations journal | Availability; wrong state can disable components or the site |
| A8 | Media and stored files | Integrity; an executable upload gives code execution |
| A9 | Audit trail and logs | Accountability; logs can leak secrets or personal data |
| A10 | Release artifacts and dependency graph | Supply-chain compromise of every deployment |
| A11 | Job queue, schedules and outboxes (M3) | Integrity of deferred work: scheduled publishing, erasure, cleanup; a lost event leaves data that should be gone |
| A12 | Storage credentials and signed URLs (M3) | Read or write access to every stored object; a leaked signed URL gives access to one private file |

## 3. Actors

| Actor | Trust |
| --- | --- |
| Anonymous visitor | Untrusted |
| Authenticated user (reader, author, editor) | Trusted for their permissions only |
| Administrator | Trusted for configuration and extension installation |
| Operator (shell, deployment, database) | Trusted |
| In-process extension | Trusted code, but possibly faulty |
| External identity provider (M2) | Trusted for assertions it signs, for its own users only |
| Job runner: cron, pseudo-cron, worker (M3) | Trusted code with system privileges; acts for an actor only within limits re-checked at run time (TM-60) |
| Object storage service, S3-compatible (M3) | Partially trusted: trusted to keep and return bytes; its responses are data, its error texts are not shown |
| Mail relay (M3) | Partially trusted: trusted to deliver; message content assumed readable by intermediaries |
| Dependency maintainers and package registries | Partially trusted; verified by lock files, audit and checksums |
| External attacker on the network | Untrusted |

## 4. Trust boundaries and data flows

```text
          Internet                     │ web server / ingress │           PHP process            │  storage
 visitor ─HTTP──► TB1 ──► public/index.php ──► pipeline ──► module handlers ──► TB4 ──► PostgreSQL
 Studio  ─HTTP──►                         (correlation, locale,        │                 TB5 ──► var/, storage/
                                           error, body limit, routing) │
 IdP     ─redirect/assertion─► TB2 (post-1.0) ─────────────────────────►│
 operator ─shell─► TB3 ──► bin/charta ─────────────────────────────────┘
 admin   ─package upload─► TB6 (M5) ──► staging ──► validation ──► atomic swap ──► extensions/
 cron / pseudo-cron / worker ─► TB9 (M3) ──► queue claim ──► job handlers ──► TB4, TB10, TB11
 application ─S3 API (HTTPS)─► TB10 (M3) ──► object storage
 application ─SMTP / mail API─► TB11 (M3) ──► mail relay ──► user mailbox
 maintainer ─release─► TB7 ──► archives, image, SBOM ──► operators
 Composer/registry ─dependencies─► TB7
```

| ID | Boundary | Crossing data |
| --- | --- | --- |
| TB1 | Network → HTTP entrypoint | Requests from anyone |
| TB2 | Identity provider → application (post-1.0) | Redirects, tokens, assertions |
| TB3 | Shell → CLI | Commands of the operator |
| TB4 | Application → database | SQL with parameters |
| TB5 | Application → file system | State, markers, cache, logs, media |
| TB6 | Admin UI → code directory (M5) | Extension packages |
| TB7 | Supply chain → deployment | Dependencies, release artifacts |
| TB8 | Core → extension (in process) | Registrations, hooks, contracts |
| TB9 | Queue and outbox → job handlers (M3) | Job payloads, outbox events, schedules |
| TB10 | Application → object storage (M3) | Objects, keys, credentials, signed URLs |
| TB11 | Application → mail relay (M3) | Password reset and notification messages |

## 5. Threats and controls

Status: the milestone that delivers the control. **M0** and **M1** controls are implemented and tested now; a later milestone means required by that milestone. Evidence names the test or the ADR that proves the control.

### TB1 — HTTP entrypoint

| Threat (STRIDE) | Control | ID | Status | Evidence |
| --- | --- | --- | --- | --- |
| Information disclosure through error pages (I) | RFC 9457 problem+json with a stable code and a localized title; no message, trace or path; anonymous 503 always says `kernel.unavailable` | TM-01 | M0 | HTTP error mapping tests with a throwing handler (ADR-022) |
| Information disclosure through server headers (I) | `expose_php=0` in the dev server; hosting profiles require it | TM-02 | M0 (dev), M6 (profiles) | `compose.yaml`; ADR-009 |
| Denial of service through large bodies (D) | Body limit before routing, bounded reads | TM-03 | M0 | Body limit middleware tests |
| Denial of service through header parsing (D) | `Accept-Language` capped (512 bytes, 32 entries) | TM-04 | M0 | Locale negotiator tests |
| Log and header injection (T) | `X-Request-Id` accepted only as `[A-Za-z0-9-]{8,64}`, otherwise generated | TM-05 | M0 | Correlation ID tests |
| Unrouted or undocumented endpoints (E, I) | Routes only from the `http.routes` registry; every route documented, route coverage test | TM-06 | M0 (registry), M0 OpenAPI pipeline (coverage) | ADR-022; ADR-010 rev. 2 |
| Readiness probe leaks internal state (I) | `/healthz` answers before boot with no detail; `/readyz` reports a status only | TM-07 | M0 | Health endpoint tests |
| Unauthorized access to operations (E, I) | Deny by default, server-side RBAC per resource and action, negative tests for every protected operation | TM-08 | M2 (implemented; PostgreSQL 18 and 19 evidence) | ADR-007; ADR-025 sections 4 and 8; ADR-026 implementation notes. Authentication: `tests/fixtures/identity/IdentityAuthCases.php`, run by `tests/integration/Identity/IdentityAuthPg18Test` and `Pg19Test` (every `/api` path needs a session, unknown paths included). RBAC: `tests/unit/Identity/Authz/RbacAuthorizerTest`, `tests/unit/OpenApi/RouteCoverageTest`, matrix `tests/fixtures/authz/AuthorizationMatrix.php` run by `tests/integration/Identity/IdentityAuthorizationMatrixPg18Test` and `Pg19Test`; `tests/integration/Content/ContentAuthzPg18Test` and `Pg19Test`; admin API `tests/integration/Identity/IdentityUserAdminPg18Test` and `Pg19Test` |
| Cross-site request forgery (T) | CSRF tokens for cookie sessions; `SameSite` cookies; no state change on safe methods | TM-09 | M2 (implemented; PostgreSQL 18 and 19 evidence) | ADR-007; ADR-025 section 4; `tests/unit/Identity/Auth/AuthenticationMiddlewareTest`; `IdentityAuthCases` (CSRF and Origin matrix on POST, PUT, PATCH, DELETE) |
| Cross-origin abuse (I) | CORS deny by default; explicit allowlist for Studio and frontends | TM-10 | M2 (implemented) | ADR-007; ADR-025 section 4; `tests/unit/Http/CorsMiddlewareTest`; `tests/unit/Http/OriginPolicyTest`; CORS preflight in `IdentityAuthCases` |
| Brute force and enumeration (S, D) | Rate limits on authentication and recovery; same response for unknown and known accounts | TM-11 | M2 (implemented; PostgreSQL 18 and 19 evidence) | ADR-007; ADR-025 sections 5 and 7; `IdentityAuthCases` (identical 401 bodies, throttle with `Retry-After`); `IdentitySessionCases` (throttle window reset) |
| Cross-site scripting in rendered output (T, I) | Content stored without HTML except `core/html`; contextual escaping; allowlist sanitizer; URL scheme allowlist; Content-Security-Policy on rendered pages | TM-12 | M1 (format, escaping), M4 (CSP) | ADR-006; ADR-014 |
| Unauthenticated preview of drafts (I) | Preview requires authentication and the read permission on the draft | TM-13 | M2 (implemented; PostgreSQL 18 and 19 evidence) | ADR-014; ADR-027 section 5; `GET /api/v1/contents/{id}/preview` answers `Cache-Control: private, no-store`; `tests/integration/Content/ContentAuthzPg18Test` and `Pg19Test` (draft read rules, 404 without draft read) |
| Swagger UI used as an attack console (E) | Document and Swagger UI denied by default (`core.api_docs.read`, granted only to `admin`); `http.api_docs.public` off by default; page CSP `default-src 'none'` with `script-src 'self'`; no stored tokens (`persistAuthorization: false`); no automatic calls (`tryItOutEnabled: false`); `validatorUrl: null` (no external request); vendored assets, no CDN | TM-14 | M2 (implemented; PostgreSQL 18 and 19 evidence) | ADR-010 rev. 2 and its revision note; `tests/integration/Core/ApiDocsPg18Test`; `tests/unit/Core/VendoredSwaggerUiTest` |
| Denial of service through large uploads (D) | Streaming upload to a temporary file outside the document root; per-route size limit before reading the body; 413 with a stable code | TM-44 | M3 (pending the media ADR) | ADR-016; planned upload limit tests |
| Stored XSS or content sniffing through uploads (T, I) | MIME type detected from the content and checked against an allowlist; client type and file name ignored; no inline delivery for types outside an inline allowlist (SVG and HTML never inline); `X-Content-Type-Options: nosniff`; `Content-Disposition: attachment`; restrictive CSP on media responses | TM-45 | M3 (pending the media ADR; delivery headers proposed in ADR-029 §5) | ADR-016; ADR-029 §2, §5 |
| Unauthorized access to private media (I) | Authorized delivery endpoint per media item; RBAC check before reading storage; 404 on denial; `Cache-Control: private, no-store`; key secrecy is not access control | TM-46 | M3 (proposed) | ADR-016; ADR-029 §5; to be added to `AuthorizationMatrix` |
| Leaked signed URL (I) | Issued only after authorization; TTL at most `storage.signed_url.ttl_seconds` (default 300 s, maximum 3600 s); never logged, stored or put in audit details | TM-47 | M3 (proposed) | ADR-029 §5; planned log capture test |
| Pseudo-cron used as a denial-of-service amplifier (D) | Runs only after the response is sent; minimum interval, time and job budget; advisory lock (one run at a time); skipped when cron or a worker ran recently; can be disabled; a request cannot select jobs | TM-48 | M3 (proposed) | ADR-028 §8 |
| New M3 operations outside the authorization matrix (E, I) | Every media, taxonomy and jobs operation is in `AuthorizationMatrix` with an allowed and a denied role; route coverage test; every collection paginated (TM-25) | TM-49 | M3 | ADR-026 implementation notes; `RouteCoverageTest` |

### TB2 — Identity providers (SSO, post-1.0)

| Threat | Control | ID | Status | Evidence |
| --- | --- | --- | --- | --- |
| Forged or replayed assertions (S) | Maintained OIDC and SAML libraries; verify issuer, audience, signature, expiry, nonce, state, PKCE; SAML recipient, correlation and replay cache | TM-15 | post-1.0 | ADR-007 |
| Account takeover by email match (S, E) | Link external identities to stable provider subject IDs, never to email alone | TM-16 | post-1.0 | ADR-007 |
| Escalation through group claims (E) | Explicit group-to-role mapping; no implicit administrator; protected local emergency administrator | TM-17 | post-1.0 | ADR-007 |
| Session fixation and theft (S) | Session rotation on login and privilege change; `Secure`, `HttpOnly`, `SameSite` cookies; server-side revocation | TM-18 | M2 (implemented; PostgreSQL 18 and 19 evidence) | ADR-007; ADR-025 section 3; `tests/unit/Identity/Presentation/SessionCookieTest`; `IdentitySessionCases` (rotation, revocation); `IdentityAuthCases` (cookie attributes) |

### TB3 — CLI

| Threat | Control | ID | Status | Evidence |
| --- | --- | --- | --- | --- |
| A broken module locks the operator out (D) | Recovery commands (`component:list`, `install`, `enable`, `disable`) run without booting non-core modules | TM-19 | M0 | CLI recovery tests (ADR-022) |
| Secrets printed in diagnostics (I) | Invalid configuration reports the key and code, never the value; exit code 78 | TM-20 | M0 | Configuration and CLI tests |
| Destructive migration by mistake (T, D) | Explicit flag, verified backup and tested restore; migration credentials separate from runtime credentials where possible | TM-21 | M1 | ADR-004 |

### TB4 — Database

| Threat | Control | ID | Status | Evidence |
| --- | --- | --- | --- | --- |
| SQL injection (T, I, E) | Parameterized SQL; dynamic identifiers from allowlists and quoted by the dialect; no SQL in controllers, themes or public extension APIs | TM-22 | M1 (implemented; PostgreSQL 18 and 19 evidence) | ADR-023 §3–§4 (typed named bindings, `Dialect::quoteIdentifier` allowlist); `tests/integration/Database/BindingPg18Test` and `BindingPg19Test`; `tests/integration/Content/ContentRepositoryPg18Test` and `Pg19Test` (bound filter values); no SQL in `packages/content/src/Presentation`, `packages/http/src` or `packages/core/src` |
| Cross-owner data corruption (T) | Owner-scoped tables and migrations; no transaction across owners; outbox for cross-owner consistency; no core connection passed to plugins | TM-23 | M1 | ADR-012; GR-006 |
| Excessive database privileges (E) | Runtime role without DDL; migration role separate where the hosting allows | TM-24 | M1 | ADR-004 |
| Unbounded queries (D) | Pagination limits on every collection operation | TM-25 | M1 (item and revision lists) | `PageRequestTest`; `ContentApiCases` and `ContentApiPg18Test`/`Pg19Test` (limit 1 to 100, invalid limit and cursor); `ContentUseCasePg18Test`. `GET /api/v1/content-types` is not paginated: its list comes from the type files, not from the database |
| Duplicate or lost job execution (T, D) | Claim with `FOR UPDATE SKIP LOCKED` in a short transaction; lease with expiry; completion conditional on the lease holder; attempts counted at claim; handlers idempotent and state-checking | TM-50 | M3 (proposed) | ADR-028 §4; planned concurrent claim and crash tests on PostgreSQL 18 and 19 |
| Lost or skipped outbox events (T) | Event written in the same owner transaction as the change; dispatcher cursor `(tx_id, id)` below `pg_snapshot_xmin`; deduplication key per event and subscription; replay after cursor reset is harmless | TM-51 | M3 (proposed) | ADR-012; ADR-028 §6; planned out-of-order commit test |
| Cross-owner writes through the queue or the outbox (T) | One outbox per owner; the dispatcher only reads source tables; public `enqueue()` refused inside an active transaction; database grants in the hardened profile | TM-52 | M3 (proposed), M6 (grants) | ADR-012; ADR-028 §1, §5, §6 |
| Queue flooding and unbounded growth (D) | Deduplication keys; priorities; `single` concurrency per type; payload limits (64 KiB jobs, 16 KiB events); retention of succeeded and dead jobs and of dispatched events | TM-53 | M3 (proposed) | ADR-028 §3, §4, §6, §9 |
| Outbox stall by a long open transaction (D) | `jobs:status` shows the age of the oldest undispatched event per source; `idle_in_transaction_session_timeout` in the hosting profiles | TM-54 | M3 (status), M6 (profiles) | ADR-028 §6 |

### TB5 — File system

| Threat | Control | ID | Status | Evidence |
| --- | --- | --- | --- | --- |
| Corrupt or concurrent state writes (T, D) | Component state under `flock`, atomic rename, compare-and-set, fail closed on corrupt state | TM-26 | M0 | State store tests (ADR-020) |
| Forged boot markers quarantine a component (T, D) | Markers only in `var/state/boot/`; TTL; future-dated markers judged by file mtime with a 60 s allowance | TM-27 | M0 | Fault guard tests (ADR-020) |
| Code or configuration served by the web server (I) | Document root is `public/` only; runtime writes only to `var/`, `storage/` and, when enabled, `extensions/` | TM-28 | M0 (layout), M0 writable-path test | ADR-009 |
| Executable upload (E) | Storage outside the document root; verified MIME type; size limits; no execution; random storage names. ADR-029: extension only from a fixed MIME map that never yields a server-interpreted extension; files `0640`/`0644`, never an execute bit; S3 objects private, no ACLs; public local disks only through an operator alias without script execution | TM-29 | M3 (proposed) | ADR-016; ADR-029 §2, §4; planned `DiskContractTestCase` |
| Path traversal in storage keys (T, I) | Keys validated by the storage port; no user-controlled paths. ADR-029: `StorageKey` grammar checked before any I/O (no `..`, no leading slash, no empty segment, lower case, at most 512 bytes); Flysystem path normalization as a second layer | TM-30 | M3 (proposed) | ADR-016; ADR-029 §2; planned key tests |
| Storage root inside the document root or the code (I, E) | Boot fails with `storage.local.root_unsafe` when `storage.local.root` resolves inside `public/` or a code directory | TM-55 | M3 (proposed) | ADR-029 §3 |
| Malformed or hostile JSON (T, D) | Strict decoder with duplicate-key rejection, size and depth limits, for configuration, manifests, catalogs, fragments and content | TM-31 | M0 | ADR-019 tests |

### TB6 — Extension installation (M5)

| Threat | Control | ID | Status | Evidence |
| --- | --- | --- | --- | --- |
| Unauthorized code installation (E) | `extensions.install` permission, reauthentication, audit; UI installation disabled by a flag on immutable deployments | TM-32 | M5 | ADR-008 |
| Zip slip and symlink attacks (T) | Staging outside the document root, path traversal and symlink checks, size limits | TM-33 | M5 | ADR-008 |
| Code execution during validation (E) | Manifests are JSON only; validation executes no package code | TM-34 | M0 (manifests), M5 (packages) | ADR-020; ADR-008 |
| Tampered package (T) | Checksum, and signature when available | TM-35 | M5 | ADR-008 |

### TB7 — Supply chain

| Threat | Control | ID | Status | Evidence |
| --- | --- | --- | --- | --- |
| Vulnerable dependency (E, I) | Locked dependencies; `composer audit` in the local matrix; dependency ADR for significant packages | TM-36 | M0 | `composer audit` run; AGENTS.md §5 |
| Malicious dependency update (T) | Lock file reviewed in diffs; no install scripts from unreviewed sources; small dependency graph | TM-37 | M0 | Review policy |
| Tampered release artifact (T) | SHA-256 checksums and SBOM per artifact; signatures with ADR-008 | TM-38 | M6 | ADR-009 |
| Secrets in the repository (I) | `config/charta.json` ignored; example configuration without values; synthetic test data only | TM-39 | M0 | `.gitignore`; GR-018 |

### TB8 — Core and extensions in process

| Threat | Control | ID | Status | Evidence |
| --- | --- | --- | --- | --- |
| A faulty extension breaks the site (D) | Transactional registration; quarantine on boot failure; fatal errors caught by the fault guard; core failure fails safely with 503 | TM-40 | M0 | Lifecycle and fault guard tests (ADR-003, ADR-020) |
| An extension overrides core services or messages (T, E) | Owner tracking in the container; registry collision detection; catalogs namespaced by owner, no arbitrary override | TM-41 | M0 | Container, registry and catalog tests |
| A listener changes a security decision (E) | Filters cannot alter security policy; authorization decided by the core | TM-42 | M2 (partial: authorization is decided in the identity use cases and the `Authorizer`; the event and filter API of Kernel specification 5.2 does not exist yet, so the control holds by absence; re-verify when M5 adds listeners) | `packages/identity/src/Authz/RbacAuthorizer.php`; ADR-026 section 3; Kernel specification 5.2 |
| Shortcode abuse (D, E) | Deterministic parser with limits; no recursive regex; no class dispatch from content | TM-43 | M5 | ADR-013 |

### TB9 — Job runner (M3)

| Threat | Control | ID | Status | Evidence |
| --- | --- | --- | --- | --- |
| Code dispatch from job data (E) | Handler resolved only from the `jobs.types` registry; payloads are data, never class or service names; strict JSON decoder and a JSON Schema per payload version (GR-011) | TM-56 | M3 (proposed) | ADR-028 §2, §3 |
| Secrets or personal data in payloads and job errors (I) | Payloads carry identifiers only; key denylist test (`password`, `token`, `secret`, `email`); `last_error` stores a stable code and an exception class, never a message or trace | TM-57 | M3 (proposed) | ADR-028 §2, §3 |
| A faulty handler blocks the queue or the runner (D) | Each job isolated; attempts counted at claim, so crash loops end in `dead`; jobs of a quarantined or disabled module are not claimed and are listed as orphaned; worker exits after job and memory limits | TM-58 | M3 (proposed) | ADR-028 §2, §4, §8; ADR-003 |
| State leakage between jobs in a worker (I, E) | `resetRequestScope()` after each job; no transaction or principal reused across jobs (K08) | TM-59 | M3 (proposed) | ADR-028 §8; ADR-020 |
| A deferred action outlives the actor's permission (E) | A job that acts for a user (for example scheduled publishing) stores the actor UUID and re-authorizes the actor and re-checks the resource state at run time; the audit row records the actor and the `system` executor | TM-60 | M3 (open: to be decided in the scheduled publishing design, ADR-027 open point) | ADR-026; ADR-027 |
| External side effect repeated by a transaction retry (T) | No network call inside a transaction; storage adapters refuse calls inside an active transaction (`storage.call.inside_transaction`); external calls after commit and idempotent | TM-61 | M3 (proposed) | ADR-017; ADR-028 §4; ADR-029 §6 |

### TB10 — Object storage (M3)

| Threat | Control | ID | Status | Evidence |
| --- | --- | --- | --- | --- |
| Storage credential exposure (I) | `storage.s3.secret_access_key` env-only; values never in diagnostics, exceptions or logs; least-privilege bucket credentials in the hosting profiles | TM-62 | M3 (proposed), M6 (profiles) | ADR-029 §3, §9 |
| Server-side request forgery or interception through the endpoint (S, I) | Endpoint set by operator configuration only, never by user input; `https` required except loopback for tests; TLS verification on | TM-63 | M3 (proposed) | ADR-029 §3 |
| Public exposure of private objects (I) | Objects written private; no ACL calls; public delivery only for public disks through a configured base URL; test that an anonymous GET fails | TM-64 | M3 (proposed) | ADR-029 §4; planned SeaweedFS test |
| Overwrite or loss of objects (T, D) | Keys immutable (no overwrite); object written before the metadata commit; tombstone first and delayed delete after a grace period; reconciliation removes orphans only after 24 hours | TM-65 | M3 (proposed) | ADR-016; ADR-029 §6, §7, §8 |
| Backend error details reach clients (I) | Library exceptions mapped to `storage.*` codes; bucket, endpoint and key of private files never in responses or logs | TM-66 | M3 (proposed) | ADR-029 §7, §9 |

### TB11 — Outbound mail (M3, pending a mail ADR)

| Threat | Control | ID | Status | Evidence |
| --- | --- | --- | --- | --- |
| Reset link poisoning through the `Host` header (S, E) | Links built from a configured base URL, never from request headers | TM-67 | M3 (pending ADR) | ADR-025 open point "email-based password reset" |
| Mail header injection (T) | Maintained mail library; addresses validated; no CR or LF in header values; templates from message catalogs, user values escaped | TM-68 | M3 (pending ADR) | AGENTS.md §5 |
| Account enumeration through the reset request (I) | Same response and similar timing for known and unknown accounts; mail sent by a job after the response; reset throttle unchanged (TM-11) | TM-69 | M3 (pending ADR) | ADR-025 section 7; ADR-028 |
| Reset token exposure in mail (I) | Token single-use, one-hour lifetime, stored hashed; mail job payload carries the user UUID and the token ID only, the token is generated at send time or held encrypted | TM-70 | M3 (pending ADR) | ADR-025; ADR-028 §3 |

## 6. Privacy and logging

- Logs carry the correlation ID, the error code and the component ID. They never carry secrets, tokens, passwords, request bodies or full IP addresses unless the data policy allows it (ADR-018). (M0: the only log is the missing-message reporter, which writes the locale and key only.)
- The audit trail (M2, ADR-026 section 4) records who did what to which resource. The code has no UPDATE or DELETE path for audit rows. The database role that enforces this (no UPDATE or DELETE grant) is part of the hardened profile (M6), so it is not enforced yet. Retention follows the data policy (not implemented yet).
- **M3 data policy (ADR-018).** Retention applies to jobs, outbox events, sessions and audit rows. Erasure runs through the outbox and jobs (TM-51), so a lost event means data not erased: the outbox controls are privacy controls too. Revisions keep author UUIDs; erasure pseudonymizes the person behind the UUID.
- **Uploaded files are personal data carriers.** Images can hold location and device metadata (EXIF, XMP). The media ADR decides whether metadata is stripped from originals, from derivatives or both. Media is a declared personal data category of the media module.
- Personal data inventory: modules and extensions declare the personal data they store (`personalData` in manifests), which feeds records of processing under GDPR art. 30.
- **NIS2 note.** Deployments in essential or important entities must handle incidents and supply-chain risk. The project supports them with the SBOM, checksums, `SECURITY.md`, audit trails and hosting guidance. It does not make a deployment compliant by itself.

## 7. Residual risks (accepted for now)

| Risk | Why accepted | Revisit |
| --- | --- | --- |
| `exit()` in a module is quarantined only after the marker TTL | Detecting it needs a supervisor process | M6 |
| Quarantine events go only to the PHP error log | No logger before M1 or M2 | Logger introduction |
| No authentication or authorization in M0 and M1 | The M1 slice stays local and not exposed (Foundation §12) | Authentication (ADR-025) and authorization (ADR-026) closed in M2 |
| Shared hosting cannot guarantee read-only code | WordPress-like reach is a requirement; profile documented as reduced protection | M6 |
| Trusted in-process extensions | Process isolation is out of scope before 1.0 | Post-1.0 |
| Deferred work is delayed without cron or traffic | Pseudo-cron depends on requests; ADR-017 accepts the delay; the last run time is visible | M6 (hosting profiles) |
| Standard profile enforces owner separation of queue and outbox by contract only | One runtime role on shared hosting (ADR-012) | M6 (hardened profile grants) |
| The application cannot verify that a public local disk alias disables script execution | Web server configuration is outside the application | M6 (hosting profiles) |
| S3 behaviour tested on SeaweedFS only | The project tests the S3 API, not every product; Garage optional | Before 1.0 (support matrix) |

## 8. Review

- Reviewed at the start of each milestone, and whenever a new trust boundary, dependency or public endpoint is added.
- An independent security review happens before the first stable release (Foundation §9).
- Every control marked with a milestone becomes an acceptance criterion of that milestone's epics.
- **M3 review (2026-12-19, v0.2).** New boundaries TB9 (job runner), TB10 (object storage) and TB11 (outbound mail); new controls TM-44 to TM-70; TM-29 and TM-30 refined. Controls marked "proposed" become binding with ADR-028 and ADR-029; controls marked "pending" need the media, taxonomy, data policy configuration and mail ADRs. TM-60 is an open design point. Not reviewed: the M2 code against the new boundaries beyond TM-11 and TM-49.
