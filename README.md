# charta-vacua
Charta Vacua: an experimental open-source CMS framework. Inspired by WordPress. Designed for decades to come.

Status: Early development. M0 is complete; M1 (content slice) is in progress. Not usable yet.

## Kernel

The kernel (`packages/kernel/src`) is a library. The composition root in `bootstrap/application.php` boots it for the HTTP and CLI entrypoints (see [Entrypoints](#entrypoints)). Implemented in M0 ([ADR-020](docs/adr/ADR-020-kernel-contracts-m0.md)):

- **Errors:** `ErrorCode` enums and `KernelException`, with stable codes such as `kernel.container.circular_dependency`.
- **Container:** PSR-11 container with singleton, request and transient scopes. Explicit factories only; no autowiring.
- **Manifests:** `module.json` version 1, parsed with strict JSON. Only `kind: module` is accepted. Discovery and dependency resolution never execute module code.
- **Lifecycle:** component states in a JSON store under a state directory that the caller provides. A failing non-core component is marked Failed and boot continues without it. A failing core component stops the boot with `kernel.lifecycle.core_failed`.
- **Interface i18n** (`packages/i18n`, [ADR-021](docs/adr/ADR-021-i18n-catalogs.md)): message catalogs in `<module root>/locales/<locale>.json`, with ICU MessageFormat patterns. The `en` catalog is the source for every owner. The `Translator` falls back through the locale chain, negotiates `Accept-Language` and reports text direction. The repository test `tests/unit/I18n/RepositoryCatalogsTest.php` validates every catalog in `packages/*/locales` and `modules/*/locales`; it runs with `composer test`.

Message keys have four segments, `<module>.<component>.<kind>.<id>`. The kind is `info`, `warning`, `error` or `label` (ADR-021, revision 2). Error codes do not change. Each error message key is derived from its code, so `http.not_found` uses `core.http.error.not_found`. Examples from the core catalog: `core.cli.label.list_summary` (help text), `core.cli.info.component_changed` (success message), `core.cli.error.usage_unknown_command` (error message). The owner module name is the first segment; for `acme/blog-tools` it is `blog_tools`.

A non-core module contributes its catalog directory through the registry `i18n.catalogs` (key `default`). The directory must be inside the module root. Core catalogs are given by the composition root. Authorized message overrides are not implemented in M0.

## Documentation

- [Foundation v0.3](docs/CHARTA-VACUA-FOUNDATION-v0.3.md): requirements and architecture.
- [ADR index](docs/adr/README.md): architecture decisions and their status.
- [Threat model](docs/THREAT-MODEL.md): assets, trust boundaries and required controls (M0).
- [Contributing](CONTRIBUTING.md) and [AGENTS.md](AGENTS.md): contribution and engineering rules.
- [Security policy](SECURITY.md): how to report vulnerabilities.
- [Roadmap](ROADMAP.md): MVP criteria and postponed requests.
- [License](LICENSE): Apache License 2.0.

## Development

There is no hosted CI. Verification runs locally in Podman containers.

### Requirements

- Podman with `podman compose` (or `podman-compose`).

### Quick start

Run all commands from the repository root.

```sh
# Build the PHP 8.5 and PHP 8.6 CLI images.
podman compose build php85 php86

# Start PostgreSQL 18 and 19 in the background.
podman compose up -d pg18 pg19

# Wait until both databases accept connections. "up -d" does not wait for healthchecks.
until podman compose exec pg18 pg_isready -U charta -d charta_test >/dev/null 2>&1 \
   && podman compose exec pg19 pg_isready -U charta -d charta_test >/dev/null 2>&1; do sleep 2; done

# Install dependencies (writes vendor/ in the repository).
podman compose run --rm php85 composer install

# Run the full check on PHP 8.5.
podman compose run --rm php85 composer check
```

To run the tests on PHP 8.6, use `php86` instead of `php85`. Do not run `composer check` on `php86`: the lint step fails there by design (see below).

The PHP services mount the repository at `/app`. The database services have no volumes, so their data is lost on `podman compose down`.

### Composer scripts

| Command | What it runs |
| --- | --- |
| `composer lint` | `php-cs-fixer fix --dry-run --diff`: reports style issues, changes nothing. |
| `composer lint:fix` | `php-cs-fixer fix`: applies style fixes. |
| `composer analyse` | `phpstan analyse` (`phpstan.neon.dist`). |
| `composer test` | `phpunit`, all suites. |
| `composer test:unit` | `phpunit --testsuite unit`. |
| `composer test:integration` | `phpunit --testsuite integration`. Needs the PostgreSQL services. |
| `composer check` | `composer validate --strict`, `lint`, `analyse`, `test`. |

Run them with `podman compose run --rm php85 composer <script>`.

Lint runs on PHP 8.5 only. PHP-CS-Fixer 3.95 refuses to run on PHP 8.6, so `composer lint` and `composer check` must use the `php85` service.

### Test database settings

The integration tests read these variables. The DSNs use the Compose service names (`pg18`, `pg19`) as host names, so they work only inside the Compose network, not from the host.

| Variable | Value in `compose.yaml` |
| --- | --- |
| `CHARTA_TEST_PG18_DSN` | `pgsql:host=pg18;port=5432;dbname=charta_test` |
| `CHARTA_TEST_PG19_DSN` | `pgsql:host=pg19;port=5432;dbname=charta_test` |
| `CHARTA_TEST_PG_USER` | `charta` |
| `CHARTA_TEST_PG_PASSWORD` | `charta` (synthetic, local only) |

The credentials are for the local test database only. Do not reuse them elsewhere.

### Vendor directory

`vendor/` is managed by Composer. Do not edit it. It is excluded from Git.

## Configuration

Application configuration is resolved from three sources. Lowest precedence first:

1. The default in the schema.
2. An installation JSON file, when the application is given one.
3. An environment variable. It overrides the file.

A key maps to an environment variable by prefixing `CHARTA_`, upper-casing the key, and replacing each `.` with `__`. For example, `database.host` maps to `CHARTA_DATABASE__HOST`.

- Environment values are parsed strictly. `Bool` accepts `true`, `false`, `1` and `0`. `Int` accepts only canonical decimal integers. `StringList` expects a JSON array of strings. `StringListMap` expects a JSON object whose keys are non-empty, non-numeric strings and whose values are non-empty arrays of non-empty strings, for example `CHARTA_CONTENT__FALLBACK='{"it-CH":["it","en"]}'`. A string value can be empty.
- An unknown key in the JSON file is an error. An unknown `CHARTA_*` variable is ignored, because the environment is shared with other tools.
- All violations are collected and reported together, with stable codes under `kernel.config.*` (for example `kernel.config.type_mismatch`). Errors include the key and source, never the value.

### Configuration keys (M0)

The kernel schema, with the composition root checks, is in `packages/kernel/src/Configuration/KernelConfigSchema.php`. The file `config/charta.json` is optional and git-ignored. Copy `config/charta.example.json` to start from it.

| Key | Type | Default | Environment variable | Notes |
| --- | --- | --- | --- | --- |
| `kernel.state_dir` | string | `var/state` | `CHARTA_KERNEL__STATE_DIR` | A relative path is resolved against the project root. `var/` is git-ignored. |
| `kernel.marker_ttl` | int, 1 or more | `60` | `CHARTA_KERNEL__MARKER_TTL` | Age in seconds after which a leftover boot marker quarantines its component (crash recovery). |
| `i18n.default_locale` | string (BCP 47) | `en` | `CHARTA_I18N__DEFAULT_LOCALE` | Must be one of `i18n.supported_locales`. |
| `i18n.supported_locales` | string list (BCP 47) | `["en"]` | `CHARTA_I18N__SUPPORTED_LOCALES` | JSON array in the environment, for example `["en","it"]`. The example file lists `en` and `it`. |
| `http.max_body_bytes` | int, 1 or more | `1048576` | `CHARTA_HTTP__MAX_BODY_BYTES` | Larger request bodies get 413 `http.payload_too_large`. |

Precedence follows the general rules above: environment over `config/charta.json` over defaults. An invalid value gives HTTP 503 `kernel.unavailable` and CLI exit code 78. The CLI prints the violation codes and key names, never the values.

### Configuration keys (M1)

| Key | Type | Default | Environment variable | Notes |
| --- | --- | --- | --- | --- |
| `database.host` | string | `""` | `CHARTA_DATABASE__HOST` | Empty fails with `InvalidConfiguration` (exit 78, 503 on `/readyz`) only when a connection is first used. |
| `database.port` | int, 1 to 65535 | `5432` | `CHARTA_DATABASE__PORT` | |
| `database.name` | string | `""` | `CHARTA_DATABASE__NAME` | Same rule as `database.host`. |
| `database.user` | string | `""` | `CHARTA_DATABASE__USER` | Runtime role. Use a role without DDL rights (TM-24). |
| `database.password` | secret string | `""` | `CHARTA_DATABASE__PASSWORD` | Never printed. Keep it out of `config/charta.json` when that file is shared. |
| `database.sslmode` | enum | `prefer` | `CHARTA_DATABASE__SSLMODE` | `disable`, `allow`, `prefer`, `require`, `verify-ca`, `verify-full`. |
| `database.migration_user` | string | `""` | `CHARTA_DATABASE__MIGRATION_USER` | Used by `migrate` and `migrate:status` when set. Otherwise they use the runtime role. |
| `database.migration_password` | secret string | `""` | `CHARTA_DATABASE__MIGRATION_PASSWORD` | Same rules as `database.password`. |
| `database.statement_timeout_ms` | int, 0 to 3600000 | `30000` | `CHARTA_DATABASE__STATEMENT_TIMEOUT_MS` | Runtime sessions. `migrate` runs with no timeout (`0`). |
| `content.locales` | string list (BCP 47) | `["en"]` | `CHARTA_CONTENT__LOCALES` | Locales that content may use. Must not be empty or contain duplicates. |
| `content.default_locale` | string (BCP 47) | `en` | `CHARTA_CONTENT__DEFAULT_LOCALE` | Must be one of `content.locales`. |
| `content.fallback` | string-list map | `{}` | `CHARTA_CONTENT__FALLBACK` (JSON object) | Object from a source locale to its ordered fallback chain, for example `{"it-CH": ["it", "en"]}`. Keys and chain items must be configured content locales. A source may appear once, and a chain must not repeat or contain its own source. The chain is not transitive. |
| `http.api.unauthenticated_local` | bool | `false` | `CHARTA_HTTP__API__UNAUTHENTICATED_LOCAL` | Local API switch, see [Local API](#local-api). Keep it `false` outside local development. |

`config/charta.example.json` lists the M1 keys with the example values (`database.host` `localhost`, `database.name` `charta`). It has no password. A database connection needs `database.host`, `database.name`, `database.user` and a password when the server requires one.

## Entrypoints

Both entrypoints call the same composition root, `bootstrap/application.php`. It loads the configuration, then boots the kernel on the first request that needs it. Each HTTP request creates a new application object, so a state change is seen by the next request or CLI run.

### Run locally

The `web` service in `compose.yaml` serves `public/` with the PHP built-in server on `127.0.0.1:8080`. It is for local development only. It is not a production server. The hosting profiles are defined in [ADR-009](docs/adr/ADR-009-hosting-profiles-updates.md); none is implemented in the repository yet.

```sh
# Build the PHP 8.5 image once (the web service uses the same image).
podman compose build php85

# Start the web server in the background.
podman compose up -d web

# Check the liveness endpoint, and an unknown path (problem+json, 404).
curl -si http://127.0.0.1:8080/healthz
curl -si -H 'Accept-Language: it' http://127.0.0.1:8080/nope

# Stop the server.
podman compose stop web
```

The service runs `php -d expose_php=0 -S 0.0.0.0:8080 -t public`. Only `public/index.php` is served as PHP.

### Health endpoints

| Method and path | Boots the kernel | Success | Failure |
| --- | --- | --- | --- |
| `GET /healthz`, `HEAD /healthz` | No | `200` `{"status":"ok"}` | Not applicable. Answers even with invalid configuration. |
| `GET /readyz`, `HEAD /readyz` | Yes | `200` `{"status":"ready"}` | `503` problem+json `kernel.unavailable`, without details. |

- `/readyz` also checks the database. It needs a reachable database with every core migration applied (`bin/charta migrate`). It is checked when `database.host` or `database.name` is set, or when a core module ships migration files. `charta/content` ships one, so a database is required now. The check runs on every request, with no cache.
- `HEAD` returns the headers without a body.
- Any other method on `/healthz` is not a route. It boots the kernel and returns `404 http.not_found`, or `503` if the boot fails.
- If the configuration is invalid or the boot fails, every other path returns `503` with `{"status":503,"code":"kernel.unavailable"}` (`application/problem+json`). This body has no `title` or `correlationId`, and no `X-Request-Id` header.
- Responses from the request pipeline (booted application, including problems) carry `X-Request-Id` and `Content-Language`. An incoming `X-Request-Id` is reused only if it matches `^[A-Za-z0-9-]{8,64}$`.

### Command line

Run commands from the repository root with the PHP CLI, for example in the PHP 8.5 image:

```sh
podman compose run --rm php85 php bin/charta list
podman compose run --rm php85 php bin/charta component:list --state=failed
podman compose run --rm php85 php bin/charta help component:enable
```

| Command | Purpose |
| --- | --- |
| `list` | Lists the available commands. Also the default with no arguments. |
| `help [command]` | Shows the help of a command. `<command> --help` does the same. |
| `component:list [--state=<state>]` | Lists each component with its state and reason code. `-` means a manifest without a state record. |
| `component:install <id>` | Moves a `validated` or `uninstalled` component to `installed`. |
| `component:enable <id>` | Moves an `installed`, `disabled`, `incompatible` or `failed` component to `enabled`. |
| `component:disable <id>` | Moves a component to `disabled`. Works on a `failed` component. |
| `migrate:status` | Lists the core and content migrations with their state. Exits 0 whatever the state; it does not signal pending migrations by exit code. |
| `migrate [--allow-destructive --backup-verified] [--retry-interrupted]` | Applies pending migrations (core first, then content). `--allow-destructive` and `--backup-verified` are required for a file marked `-- charta:destructive`. `--retry-interrupted` resumes after a no-transaction step was left `started`. Check the schema first (see [Database and migrations](#database-and-migrations)). |
| `content:type:list` | Lists the content types. Needs no database. |
| `content:list [--type=<id>] [--locale=<tag>] [--group=<uuid>] [--limit=<1-100>] [--cursor=<cursor>]` | Lists content items ordered by ID. Default limit 20. Prints the next cursor when there is one. |
| `content:show <id>` | Shows one item and its current revision. |
| `content:create <file.json>` | Creates an item from a JSON file in the API request format. |
| `content:revise <id> <file.json> --lock-version=<n>` | Adds a revision. `--lock-version` is the expected version (the CLI form of `If-Match`). |
| `content:delete <id> --lock-version=<n>` | Deletes an item with its revisions. Needs the expected lock version. |

The `content:*` commands (except `content:type:list`) and `migrate` need the database (see [Configuration keys (M1)](#configuration-keys-m1)). Input files are read with the strict JSON decoder and are limited to 4 MiB. Violation lines of a failed `content:*` call go to stderr. Output is tab-separated and localized through `CHARTA_LOCALE`, as for the other commands.

Options use the long form only: `--name` or `--name=value`. `--` ends the options. Module commands appear only when the kernel boots; a rejected module command is skipped and logged.

Exit codes:

| Code | Meaning |
| --- | --- |
| 0 | Success. |
| 1 | Failure, such as a boot failure, a corrupt state store or a state conflict. |
| 2 | Usage error: unknown command or option, missing argument, invalid option value. |
| 78 | Configuration error (`EX_CONFIG`). |

Errors print `<code>: <message>` on stderr. The message never contains an exception message. A boot failure prints the code of the kernel exception, or `kernel.lifecycle.core_failed` when there is none. The output language follows `CHARTA_LOCALE`, then `LC_ALL`, `LC_MESSAGES` and `LANG` (for example `it_IT.UTF-8` becomes `it-IT`). Invalid values, such as `C` or `POSIX`, are skipped. Without a valid value the output uses `i18n.default_locale`.

### Recovery

The `component:*` commands never boot non-core modules. They read the state store and the manifests directly, so they work when a module breaks the boot. Before each of them runs, discovery reads `extensions/*/module.json` and records each manifest as `validated` or `rejected`. No module code runs. Because of this, `component:list` also writes new discovery records to the state store. The discovery rules are a copy of the kernel's rules (`ManifestDiscovery` in `packages/kernel/src/Module/`); change both together.

To disable a broken extension:

```sh
podman compose run --rm php85 php bin/charta component:disable <id>
podman compose run --rm php85 php bin/charta component:list
```

- Core components (`charta/core`) are refused with `kernel.lifecycle.core_immutable`. An ID without a state record gives `kernel.lifecycle.unknown_component`. A transition the state machine does not allow (for example enabling a `validated` component) gives `kernel.lifecycle.invalid_transition`. All of these exit with code 1.
- A concurrent change to the same component gives `kernel.state.conflict` (exit 1). Run the command again after checking `component:list`.
- A corrupt or unwritable state store fails with its own error code (exit 1), in both the recovery commands and the other commands.

### Extensions (M0)

An extension is one directory with a manifest: `extensions/<name>/module.json`. Only this level is scanned. Discovery reads the JSON manifest and never runs code from the extension. A new extension is `validated`. To use it, run `component:install <id>`, then `component:enable <id>`, and then the next HTTP request or CLI run boots it.

## Database and migrations

The database package is `packages/database` ([ADR-023](docs/adr/ADR-023-database-package-migrator.md)). It uses PostgreSQL 18 or later through PDO. A connection opens on first use. Transactions go through `run` (joins an open transaction) or `runWithRetry` (retries SQLSTATE `40001` and `40P01` only, outside a transaction). Identifiers are UUIDv7 (`symfony/uid`).

Migration files live in `<module root>/migrations/pgsql/`:

- Name: `<NNNN>_<name>.sql`. `NNNN` is four digits, starting at `0001`, with no gaps. `<name>` matches `[a-z0-9_]+`.
- Immutable after release. The migrator records a SHA-256 checksum of each applied file; a changed file fails with `database.migration.checksum_mismatch`. Make a fix in a new file.
- Directives in leading SQL comments: `-- charta:no-transaction` (one statement, runs outside a transaction) and `-- charta:destructive` (needs `--allow-destructive` and `--backup-verified`).
- Each normal file runs in one transaction together with its journal row. Journal table: `cv_core_migration`. A migrator takes a session advisory lock; a second concurrent run stops with `database.migration.locked`.
- Order: module dependencies first (`charta/core`, then `charta/content`), then version.

Current core migrations: `packages/content/migrations/pgsql/0001_create_content.sql` (charta/content). `charta/core` has none yet. Its journal table is created by the migrator.

```sh
# Show the state of each migration (exit 0 in every state).
podman compose run --rm php85 php bin/charta migrate:status

# Apply the pending migrations on the local development database.
podman compose run --rm php85 php bin/charta migrate
```

Run `migrate` only on a local or ephemeral database. Destructive migrations need a verified backup and a tested restore. See [Recovery](#recovery) for the state of a `started` no-transaction step.

## Local API

The content module exposes a local JSON API under `/api/v1` ([ADR-024](docs/adr/ADR-024-content-module-m1.md) section 6). It has no authentication yet (M2). It is therefore switched off by default.

- **Exposure guard.** With `http.api.unauthenticated_local` set to `false` (the default), every `/api` path, including unknown paths, returns `403` `http.api_disabled`. `/healthz` and `/readyz` are not affected. Set it to `true` only for local development, with the local `web` service. The M2 milestone adds authorization (TM-08); until then this switch is the only access control of the API.
- **Operations.** Contract in `docs/api/openapi.json`; fragment in `packages/content/openapi/content.json`.

| Method and path | Operation ID | Success |
| --- | --- | --- |
| `GET /api/v1/content-types` | `content.type.list` | `200` |
| `GET /api/v1/contents` | `content.list` | `200` |
| `POST /api/v1/contents` | `content.create` | `201` with `Location` and `ETag` |
| `GET /api/v1/contents/{id}` | `content.get` | `200` with `ETag` |
| `DELETE /api/v1/contents/{id}` | `content.delete` | `204` |
| `GET /api/v1/contents/{id}/revisions` | `content.revision.list` | `200` |
| `POST /api/v1/contents/{id}/revisions` | `content.revision.create` | `201` with `Location` and `ETag` |
| `GET /api/v1/contents/{id}/revisions/{number}` | `content.revision.get` | `200` |

- **Concurrency.** The `ETag` is the lock version in quotes (a new item has `"0"`). `POST .../revisions` and `DELETE` require `If-Match` with that value (`428` when missing, `412` `content.item.stale` when stale). Responses are `no-store`.
- **Pagination.** `limit` is 1 to 100 (default 20). `cursor` is opaque. Items are ordered by ID; revisions by number. A `null` next cursor marks the last page. The content type list is not paginated.
- **Errors.** Problem responses (`application/problem+json`) list field errors as JSON pointers with codes, never values. Examples: `422` `content.validation.failed`, `404` `content.item.not_found`, `409` `content.slug.conflict`, `415` `http.unsupported_media_type`, `413` for a body over the limit.
- **Runtime dependency.** None on `docs/`. The API builds its request-body schemas from the module fragments in `packages/*/openapi/*.json`, which ship with the code. The assembled document is built once per application instance (per process under php-fpm, per request for a fresh instance). A deployment does not need the `docs/` directory.

## OpenAPI

The HTTP contract is a generated OpenAPI 3.1 document, `docs/api/openapi.json` ([ADR-010](docs/adr/ADR-010-openapi.md), revision 2). Do not edit it by hand. The pipeline is implemented in `packages/openapi`.

```sh
# Regenerate the document (writes docs/api/openapi.json).
podman compose run --rm php85 php bin/charta openapi:generate
# Exit 1 with openapi.output.out_of_date when the committed file differs; nothing is written.
podman compose run --rm php85 php bin/charta openapi:generate --check
```

The command accepts `--output=<path>` (a relative path is taken from the repository root). It reads the manifests only; it does not boot modules or need `config/charta.json`.

- **Fragments.** Each module keeps its fragments in `openapi/*.json` next to its `module.json`. The core module is `packages/kernel`, so its fragment is `packages/kernel/openapi/core.json`. A fragment is strict JSON (no YAML), at most 256 KiB, and a module may have at most 64 fragment files.
- **Envelope.** A fragment has `fragment: 1`, `owner` (must equal the module ID in the same module root), `tags`, `paths` and `components`. Unknown top-level keys are rejected. The generator owns `openapi`, `info`, `jsonSchemaDialect` and key order.
- **Uniqueness and references.** A path and method, an `operationId`, a tag and a component name may each exist once in the document; a collision names both owners and nothing is merged. A fragment may reference its own components and the `charta/core` components. Any other cross-owner or external `$ref` is an error.
- **Errors.** Every operation declares a `default` response that references the core problem response (`application/problem+json`, RFC 9457).
- **Adding a route.** Add the operation to a fragment in the same change as the route. The route coverage test compares the routes in `http.routes` with the documented operations, in both directions, and fails for an undocumented route. Only `charta/core` may set `x-charta-preboot: true`, which marks an operation answered before routing (`/healthz`).
- **Validation.** The document is checked offline against the official OpenAPI 3.1 schemas bundled in `packages/openapi/resources` (hashes in its `README.md`), using `opis/json-schema`. The tests also compare the committed file byte for byte with a fresh generation and check the observed responses of the core routes.

The document covers the core modules only: `charta/core` (`packages/kernel/openapi/core.json`) and `charta/content` (`packages/content/openapi/content.json`). Swagger UI and the served document (`/api/openapi.json`, `/api/docs`) are planned for M2.

## License

Apache License 2.0. See [LICENSE](LICENSE).
