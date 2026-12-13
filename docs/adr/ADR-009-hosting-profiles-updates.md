# ADR-009: Hosting profiles, packaging and core updates

- **Status:** Accepted (partial)
- **Date:** 2026-12-13
- **Requirements:** R02

## Context

The Foundation (§2) asks for compatibility with both PHP hosting and containers. ADR-008 allows extension installation from the admin UI as a reduced-protection profile. ADR-014 keeps the backend free of Node.js. ADR-017 offers pseudo-cron where system cron is missing. The M0 entrypoints (ADR-022) run under the PHP built-in server only, for development. M1 code must already respect the constraints of the target hosting, even though the hardened profiles are delivered in M6. This ADR defines those constraints.

## Options considered

| Option | Pros | Cons |
| --- | --- | --- |
| **Three documented profiles with one reference (chosen)** | Covers containers, servers and WordPress-like hosting; CI verifies the reference | Each profile has different guarantees that must be documented |
| Containers only | Simplest to verify; immutable deployments | Excludes the PHP hosting that the Foundation requires |
| Shared hosting as the reference | Widest reach | No shell or cron guarantees; weakest security baseline for CI |

## Decision

### Runtime model

- The reference SAPI is **PHP-FPM behind a web server** (nginx in the reference profile, Apache allowed). Each request is isolated: the kernel and the request scope of the container (ADR-020) are built for each request.
- Long-running worker modes (FrankenPHP worker mode, RoadRunner, Swoole) are **not supported before 1.0**. The kernel keeps request state in request-scoped services and static caches. A worker mode needs a reset contract and a dedicated ADR. FrankenPHP in classic mode (MIT) is an allowed alternative when the verification matrix tests it.
- `php -S` (the `web` service in `compose.yaml`) is for development only.
- The backend never needs Node.js. Node.js is needed only for server rendering by the Next.js frontends (ADR-014).

### File system layout

| Path | Mode | Content |
| --- | --- | --- |
| `public/` | read-only, document root | front controller and public built assets |
| `packages/`, `vendor/`, `bootstrap/`, `bin/` | read-only | code |
| `config/` | read-only for the runtime | `charta.json`; secrets come from the environment or from files outside the repository |
| `var/` | writable | state, boot markers, cache, logs (never served) |
| `storage/` | writable | local file storage adapter (ADR-016), outside the document root |
| `extensions/` | writable only when `extensions.ui_install` is true | extension packages (ADR-008) |

- **The document root must be `public/`.** A host that cannot point the document root to `public/` is not supported. There is no fallback that serves the project root behind `.htaccess` rules, because such rules are ignored by servers that do not read them and the code would then be exposed.
- Runtime code writes only to `var/`, `storage/` and, with UI installation enabled, `extensions/`. A test checks that the M0 runtime writes nowhere else.

### Profiles

1. **Container (reference).** An OCI image built from a tag. The root file system is read-only, `var/` and `storage/` are volumes, and configuration and secrets are injected. `extensions.ui_install` is false, and extensions are added at build time with Composer. Probes use `/healthz` and `/readyz` (ADR-022). Podman locally, Kubernetes or K3s in production. The verification matrix runs this profile.
2. **Server (VPS or dedicated).** nginx or Apache with PHP-FPM. A deployment user owns the code. The PHP-FPM user can read the code and can write only to the writable paths. System cron runs the job trigger (ADR-017). Releases are deployed into `releases/<version>/` and activated by an atomic switch of a `current` symlink.
3. **Shared hosting (reduced protection).** A release archive is uploaded through SFTP or the provider's panel. CLI access and system cron are optional, so pseudo-cron (ADR-017) and an admin-UI path for migrations (ADR-004, under an exclusive lock) are available. UI installation of extensions may be enabled (ADR-008). The documentation lists what this profile does not guarantee: no atomic code switch, a shared PHP process owner, and no read-only code.

### Packaging

- Every release is a tag. Its artifacts are built by a script in the repository (M6):
  - a **release archive** (`.tar.gz` and `.zip`) with `vendor/` installed using `--no-dev --classmap-authoritative`, without `.git`, tests or development configuration;
  - a **SHA-256 checksum** file and a **CycloneDX SBOM** for each archive;
  - an **OCI image** with the same content.
- The archive signature scheme is the one chosen for extension packages (ADR-008, open point). Until then, the checksums are published with the release.
- Versions follow SemVer. Before 1.0, a minor release may break compatibility, and its notes say so.

### Core updates

An update replaces code and then migrates the schema. The steps are always the same, and only the tools differ per profile:

1. **Preflight** (`bin/charta update:preflight`, or the admin UI on shared hosting): PHP version and extensions, free disk space, writable paths, and compatibility of every enabled extension with the new framework version (`requires.framework` in its manifest). Incompatible extensions are listed. With confirmation, they are disabled before the update. They never break the update (ADR-003).
2. **Backup.** A verified backup is required when the release notes mark a migration as destructive (ADR-004). Otherwise it is recommended.
3. **Maintenance mode.** A flag in `var/state/` is checked before boot, as `/healthz` is (ADR-022). Requests get 503 problem+json with `Retry-After`. `/healthz` stays 200 and `/readyz` reports not ready. The CLI sets and clears the flag.
4. **Code switch.** A new image (container), a symlink switch (server), or an upload while the maintenance mode is on (shared hosting).
5. **Migrations** (`bin/charta migrate`, M1) for the core and then for enabled extensions, in dependency order.
6. **Post-check.** Kernel boot and readiness. Then the maintenance mode is cleared.

Rules:

- **Expand and contract.** A migration that ships with release *n* must keep the schema usable by release *n − 1* (expand). Removals happen in a later release (contract). This makes rolling container updates and code rollbacks safe.
- **Rollback.** Before a contract migration runs, rolling back the code is enough. After a contract migration, recovery is a restore from the backup. There is no automatic down migration (ADR-004).
- **No core self-update from the admin UI before 1.0.** The UI shows the procedure for the profile. Core code replacement through the UI is a larger risk than extension installation, and it needs its own ADR.
- **Update notifications** never send telemetry by default. An optional check reads a static release feed, and it is off by default. Its format is decided with the release pipeline.

## Consequences

- M1 code uses `var/` and `storage/` for every write, keeps no state across requests and adds migrations with expand and contract.
- M6 delivers the release script, the image, the maintenance mode, the update commands and per-profile documentation. M0 and M1 run only the development profile and the container profile in `compose.yaml`.

## Security and portability implications

- Read-only code is guaranteed only in the container and server profiles. The shared profile is documented as reduced protection. This matters for NIS2 risk assessments of deployments in essential or important entities.
- Secrets are never written to `config/charta.json` in the archive. The example configuration holds no values.
- The release artifacts carry checksums and an SBOM, which supports the supply-chain duties of operators.

## Migration and recovery

There are no deployments yet. The first tagged release introduces the update procedure. Recovery from a failed update is code rollback before a contract migration, and backup restore after it.

## Tests

Writable-path test (M0 runtime writes only below `var/`), maintenance mode responses (M6), preflight with an incompatible extension (M6), expand and contract checked by running the release *n − 1* test suite against the release *n* schema (from the first release with migrations), and release archive content checks (no `.git`, tests or dev dependencies) (M6).

## Open points

- Archive signature scheme (with ADR-008).
- Release feed format and its opt-in update check.
- Shared hosting: the minimum provider features to support (PHP-FPM or mod_php, `.htaccess` handling) after tests on real providers.
- Worker modes after 1.0.

## Implementation notes (M1)

- **Packaging.** The local API ([ADR-024](ADR-024-content-module-m1.md) section 6) reads `docs/api/openapi.json` from the project root at runtime to validate request bodies. A release archive must therefore include `docs/api/openapi.json`, or embed the document. Without it, body-validated requests fail with `500`. The packaging script (M6) has to add this file. It does not exist yet.
- **Migrations and deployment.** The operator runs `migrate` for a release that ships a migration. `/readyz` reports not ready while a core migration is pending ([ADR-023](ADR-023-database-package-migrator.md) section 6).
