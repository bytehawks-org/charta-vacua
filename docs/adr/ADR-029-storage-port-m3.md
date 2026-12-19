# ADR-029: Storage port, adapters and library (M3)

- **Status:** Proposed
- **Date:** 2026-12-19
- **Requirements:** R09, R15
- **Builds on:** [ADR-016](ADR-016-file-storage.md), [ADR-018](ADR-018-data-policy.md), [ADR-028](ADR-028-jobs-scheduler-outbox-m3.md) (proposed)
- **Closes (when accepted):** ADR-016 open point "Library choice and dependency review". It gives a direction for "Backup of storage together with the database" (section 8). "Image derivative generation" stays with the media module ADR.

## Context

ADR-016 fixed one project-owned storage port with a local and an S3-compatible adapter, named disks, non-executable files, application-generated names and authorized delivery of private files. It left the library open. The S3 API needs request signing (AWS Signature Version 4), presigned URLs and large uploads. AGENTS.md section 5 forbids writing protocol signing and crypto by hand. The media module (M3) is the first user; exports (M6) and extension assets (M5) follow.

The configuration loader accepts only flat, typed keys (`Bool`, `Int`, `String`, `StringList`, `StringListMap`) and rejects unknown keys. Free-form disk maps with nested objects are therefore not possible without a kernel change.

## Options considered

### Library

| Option | Runtime packages added (direct and transitive) | License | Pros | Cons |
| --- | --- | --- | --- | --- |
| A. Own port, own local adapter, own SigV4 client | none | — | No dependency | Hand-written request signing and S3 error handling (refused by AGENTS.md §5) |
| B. Own port + `aws/aws-sdk-php` | `aws/aws-sdk-php`, `aws/aws-crt-php`, `guzzlehttp/guzzle`, `guzzlehttp/psr7`, `guzzlehttp/promises`, `mtdowling/jmespath.php`, `symfony/filesystem` | Apache-2.0, MIT | Reference SDK, all S3 features | Very large package (every AWS service); second HTTP stack (Guzzle) |
| **C. Own port backed by `league/flysystem` 3, `league/flysystem-local`, `league/flysystem-async-aws-s3` and `async-aws/s3`** | `league/flysystem`, `league/flysystem-local`, `league/mime-type-detection`, `league/flysystem-async-aws-s3`, `async-aws/s3`, `async-aws/core`, `symfony/http-client`, `symfony/http-client-contracts`, `symfony/service-contracts`, `symfony/deprecation-contracts` (already present), `psr/cache`, `psr/log` | MIT (all) | Mature local and S3 adapters; path normalization against traversal; one exception model; S3-only SDK; Symfony components only, not the framework (same as `symfony/uid`, GR-002) | Two upstream projects to follow (The PHP League, AsyncAws) |
| D. `league/flysystem` + `league/flysystem-aws-s3-v3` | Option B plus Flysystem | MIT, Apache-2.0 | Same Flysystem API | Same weight as B |

Package data read from Packagist on 2026-12-19 (latest stable): `league/flysystem` 3.36.0, `league/flysystem-local` 3.35.3, `league/flysystem-async-aws-s3` 3.31.0, `async-aws/s3` 3.5.0, `async-aws/core` 1.30.0, `league/mime-type-detection` 1.17.0, `aws/aws-sdk-php` 3.415.3. Versions are locked and reviewed in the implementation change, not here. `composer audit` and the transitive license list are part of that change (not executed for this draft).

### Test server for the S3 API

| Option | License | Notes |
| --- | --- | --- |
| **SeaweedFS** | Apache-2.0 | Has an S3 gateway, one container, usable in `compose.yaml` |
| Garage | AGPL-3.0 | Developed in France (EU preference); a second target, optional in the local matrix |
| A cloud provider | — | Not in the local matrix; manual check only |

The project tests against the S3 API (ADR-016), not against one product. Running an AGPL server as a test service does not change the project license, but the default matrix uses Apache-2.0 software.

## Decision

### 1. Package and port

- New package `packages/storage`, namespace `ChartaVacua\Storage`, module `charta/storage` (core, always active). It has no tables: metadata belongs to the module that stores the files (media in M3, ADR-016).
- **Option C.** Flysystem and AsyncAws types never appear in the port. Domain and module code depend only on the port, so the library can be replaced inside the adapters.

Port (sketch, not a stable signature until implemented and reviewed):

```php
interface Disk
{
    public function name(): string;

    public function visibility(): Visibility; // Public | Private, fixed per disk

    /**
     * Writes a new object. Keys are never overwritten: an existing key fails with storage.object.exists.
     * Computes SHA-256 and size while streaming.
     *
     * @param resource $stream readable stream; not closed by the call
     */
    public function write(StorageKey $key, $stream, string $mimeType): StoredObject;

    /** @return resource */
    public function readStream(StorageKey $key);

    public function stat(StorageKey $key): ?StoredObject;

    /** Idempotent: a missing key is not an error. */
    public function delete(StorageKey $key): void;

    /** Signed URL valid until $expiresAt, or null when the adapter cannot sign (local disks). */
    public function temporaryUrl(StorageKey $key, \DateTimeImmutable $expiresAt): ?string;

    /** Public URL for public disks with a configured base URL, otherwise null. */
    public function publicUrl(StorageKey $key): ?string;

    /** @return iterable<StorageKey> keys under the prefix, for reconciliation; no order guarantee */
    public function keys(StorageKeyPrefix $prefix): iterable;
}

interface DiskProvider
{
    /** @throws StorageException storage.disk.unknown */
    public function disk(string $name): Disk;
}
```

- `StoredObject` holds key, size, SHA-256 (hex), MIME type and last modified time.
- No `move`, `copy` or `rename` in M3: keys are immutable and no M3 feature needs them.

### 2. Keys

- Keys are created by the application, never from a client file name: `<prefix>/<yyyy>/<mm>/<uuidv7>[.<ext>]`.
- `StorageKey` accepts only `^[a-z0-9][a-z0-9_-]*(/[a-z0-9][a-z0-9_.-]*)*$`, at most 512 bytes, no `..` segment, no leading or trailing slash, no empty segment. Invalid keys fail with `storage.key.invalid` before any adapter call (TM-30). Flysystem path normalization is a second layer, not the only check.
- `<ext>` comes from a fixed map of verified MIME types to extensions (for example `image/png` → `png`). The map never produces an executable or server-interpreted extension (`php`, `phtml`, `phar`, `pht`, `cgi`, `pl`, `py`, `sh`, `shtml`, `htaccess`). A MIME type outside the map gets no extension. Whether SVG is accepted at all (it can carry scripts) is a media module decision.
- The original client file name, when kept, is metadata of the owning module (database), never part of the key.

### 3. Disks and configuration

- Disks are **declared by modules** in the registry `storage.disks` (key: disk name, entry: visibility and purpose). M3 declares `media_public` and `media_private` (media module). Names match `[a-z][a-z0-9_]*`, so that they map to environment variables (`.` → `__`).
- Each disk uses one of two **adapter profiles**, configured with flat keys:

| Key | Default | Notes |
| --- | --- | --- |
| `storage.local.root` | `var/storage` | Absolute or relative to the project root. Each disk uses `<root>/<disk>`. Must resolve outside `public/` and outside the code directories; otherwise boot fails with `storage.local.root_unsafe` |
| `storage.local.public_base_url` | `""` | Base URL for public local disks served by the web server from a non-executing location; empty means delivery through the application |
| `storage.s3_disks` | `[]` | Disk names that use the S3 profile; the other declared disks use the local profile |
| `storage.s3.endpoint` | `""` | `https://` required, except `http://localhost` and `http://127.0.0.1` for tests |
| `storage.s3.region` | `us-east-1` | Required by the signature, also for self-hosted servers |
| `storage.s3.bucket` | `""` | One bucket; each disk uses the key prefix `<disk>/` |
| `storage.s3.path_style` | `true` | Most self-hosted servers need path-style addressing |
| `storage.s3.access_key_id` | `""` | Env-only |
| `storage.s3.secret_access_key` | `""` | Env-only (`CHARTA_STORAGE__S3__SECRET_ACCESS_KEY`); never logged, never in diagnostics |
| `storage.s3.public_base_url` | `""` | Base URL for public S3 disks (bucket policy or CDN); empty means delivery through the application |
| `storage.signed_url.ttl_seconds` | `300` | 30 to 3600 |

- A declared disk without a usable profile (for example an S3 disk with an empty bucket) fails at first use with `storage.disk.misconfigured` (exit 78 on CLI, 503 on `/readyz` when a core disk is affected). Values are never shown.
- Several buckets or endpoints per installation are an open point (they need a kernel config type for maps of objects).

### 4. Non-executable storage (TM-29)

- The local profile writes files with mode `0640` and directories with mode `0750` (owner-only visibility in Flysystem terms for private disks, `0644`/`0755` for public disks). No file gets an execute bit.
- The local root is never inside `public/`. A public local disk is exposed by the operator through a web server alias that disables script execution; the hosting profiles (ADR-009, M6) document the alias for each server. The application cannot verify the alias, so `/readyz` does not claim it.
- On S3, objects are written private. Public delivery uses `public_base_url` (operator-configured bucket policy or CDN). The adapter never sets public ACLs, because ACL support differs between S3 implementations.
- `Content-Type` is set from the verified MIME type given to `write()`, never from a client header.

### 5. Delivery of private files

- Private files go through an authorized endpoint of the owning module (media: `GET /api/v1/media/{id}/content`, to be specified in the media ADR with OpenAPI), which streams `readStream()` with `Cache-Control: private, no-store`, `X-Content-Type-Options: nosniff` and `Content-Disposition: attachment` unless the media type is in an inline allowlist.
- On S3 disks, the endpoint may answer `302` to `temporaryUrl()` instead of streaming. A signed URL is a bearer credential: it is never logged, never stored, never put in audit `details`, and its TTL is at most `storage.signed_url.ttl_seconds`.
- Guessable public paths for private disks do not exist: the key contains a UUIDv7, but secrecy of the key is not an access control (AGENTS.md §7).

### 6. Write and delete order (no network inside a transaction)

| Operation | Order | Failure result |
| --- | --- | --- |
| Create | 1. `write()` the object; 2. commit the metadata row in the owner transaction | Object without row: orphan, removed by reconciliation |
| Delete | 1. commit a tombstone in the owner transaction, with an outbox event or a scheduled purge job (ADR-028); 2. the job calls `delete()` after the grace period | Row tombstoned, object still present until the job runs; `delete()` is idempotent |

- `write()` and `delete()` are never called inside `TransactionManager::run()` (S3 calls are network calls, ADR-017). The rule is checked in the adapters: they throw `storage.call.inside_transaction` when a transaction is active.
- Keys are never reused or overwritten, so a retried job cannot destroy a newer object.

### 7. Reconciliation

- `keys()` lets the owning module compare storage and database. The reconciliation job (media module, ADR-016) reports orphans and missing objects. It deletes orphans only when they are older than 24 hours (an object written in step 1 of a create whose step 2 is still running is not an orphan).
- Reports go to the audit or a job result, not to logs with keys of private files.

### 8. Backup with the database (direction for M6)

- Objects are immutable and deletions wait for a grace period, configurable by the owning module (default 7 days, longer than the recommended backup interval).
- A consistent backup is therefore: database snapshot first, then a copy of the storage. Objects newer than the snapshot are harmless orphans after a restore; objects deleted after the snapshot are still present during the grace period.
- The verified backup and restore procedure stays in M6 (Database specification §9).

### 9. Errors and dependencies

- Error codes start with `storage.` (`storage.key.invalid`, `storage.object.exists`, `storage.object.not_found`, `storage.disk.unknown`, `storage.disk.misconfigured`, `storage.local.root_unsafe`, `storage.backend.unavailable`, `storage.call.inside_transaction`), with English and Italian messages (ADR-021). Flysystem and AsyncAws exceptions are converted; their messages are not exposed because they can contain endpoint or bucket names.
- `composer.json` adds `ext-fileinfo`, `ext-dom`, `ext-simplexml` and `ext-filter` (required by the libraries). The PHP container image already has them (to be verified in the implementation change).
- `NOTICE` and the third-party license list are updated in the implementation change (GR-004).

## Consequences

- Eleven new runtime packages (Option C, `symfony/deprecation-contracts` is already locked), all MIT according to Packagist metadata; `symfony/http-client` 8.2 needs PHP 8.4.1 or later, which the baseline meets. The S3 code path brings `symfony/http-client` as a second HTTP client beside the PSR-7 stack of `packages/http`; it is used only for outgoing S3 requests.
- Only one S3 bucket and one endpoint in M3.
- Public local files need a web server alias set up by the operator; without it, public files are served by the application, which is slower but safe.

## Security and portability implications

- TM-29 (executable upload) and TM-30 (path traversal) get concrete controls: key grammar, extension map, file modes, root check, no public ACLs.
- New threat model entries for D1: S3 credentials (env-only, redacted), signed URL leakage (short TTL, no logging), SSRF through `storage.s3.endpoint` (operator configuration only, never user input; `https` required).
- No database construct: the port is engine-independent. Metadata tables belong to the owning modules.
- Shared hosting: the local profile needs only a writable directory outside `public/`, so the WordPress-like profile keeps working without S3.

## Migration and recovery

- No database migration. A new installation creates `<storage.local.root>/<disk>` on first write.
- Moving a disk from local to S3 is a copy of objects with the same keys, then a configuration change. The CLI command `storage:copy <disk> --to-s3` is an open point; M3 documents the manual procedure.

## Tests

- One shared contract test suite (`DiskContractTestCase`) run against the local profile and against SeaweedFS through the S3 profile, on PHP 8.5 and 8.6, in the podman matrix (`compose.yaml` gains a `seaweedfs` service, synthetic credentials only).
- Keys: traversal, absolute paths, empty segments, upper case, length, executable extensions rejected before any I/O.
- Write: no overwrite, SHA-256 and size match, modes without execute bit (local), private objects (S3: anonymous GET fails).
- Root check: roots inside `public/` or the code directories fail at boot.
- Delete: idempotent; missing key is not an error.
- Signed URL: valid before expiry, refused after expiry (SeaweedFS), never in log output (log capture test).
- Transaction rule: `write()` inside `run()` throws `storage.call.inside_transaction`.
- Errors: backend messages do not reach the client; every `storage.*` code has `en` and `it` messages.
- A Garage run is optional and recorded separately when executed.

## Open points

- Several S3 buckets or endpoints (needs a kernel configuration type for object maps).
- Multipart upload limits and the maximum object size (media ADR, with `http.max_body_bytes` and streaming uploads).
- `storage:copy` command for profile changes.
- Server-side encryption options for S3.
- Image derivatives: on upload through a job (recommended, ADR-028) or on demand (media ADR).

## Maintainer approval

Pending.
