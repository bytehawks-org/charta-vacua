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

`config/charta.example.json` lists the M1 keys with the example values (`database.host` `localhost`, `database.name` `charta`). It has no password. A database connection needs `database.host`, `database.name`, `database.user` and a password when the server requires one.

### Configuration keys (M2)

| Key | Type | Default | Environment variable | Notes |
| --- | --- | --- | --- | --- |
| `app.secret_key` | secret string: base64 of 32 bytes | none (required) | `CHARTA_APP__SECRET_KEY` | Environment only; a value in the JSON file is refused (`kernel.config.env_only`). Generate one with `php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'` and keep it outside the repository. Every command that loads settings needs it. Changing or losing it makes stored TOTP secrets unreadable (see [Recovery](#recovery)). |
| `identity.password.argon2.memory_cost` | int, KiB, 8 to 1048576 | PHP default | `CHARTA_IDENTITY__PASSWORD__ARGON2__MEMORY_COST` | Argon2id cost. A login rehashes the password when the cost changes. |
| `identity.password.argon2.time_cost` | int, 1 to 20 | PHP default | `CHARTA_IDENTITY__PASSWORD__ARGON2__TIME_COST` | Same rule as `memory_cost`. |
| `identity.password.argon2.threads` | int, 1 to 16 | PHP default | `CHARTA_IDENTITY__PASSWORD__ARGON2__THREADS` | Same rule as `memory_cost`. |
| `identity.session.idle_minutes` | int, 1 to 1440 | `30` | `CHARTA_IDENTITY__SESSION__IDLE_MINUTES` | Session idle timeout. |
| `identity.session.absolute_hours` | int, 1 to 720 | `12` | `CHARTA_IDENTITY__SESSION__ABSOLUTE_HOURS` | Session lifetime limit. An idle timeout cannot extend it. |
| `identity.token.max_days` | int, 1 to 365 | `365` | `CHARTA_IDENTITY__TOKEN__MAX_DAYS` | Longest lifetime of a personal access token. Without an expiry in the request, a token lasts 90 days. |
| `identity.mfa.issuer` | string, 1 to 64 characters | `Charta Vacua` | `CHARTA_IDENTITY__MFA__ISSUER` | Label that the authenticator app shows. |
| `identity.mfa.required_roles` | string list | `["admin"]` | `CHARTA_IDENTITY__MFA__REQUIRED_ROLES` | A user with one of these roles must enrol TOTP before other operations answer (403 `identity.mfa.enrolment_required`). Enforced since ADR-026 (E15). |
| `http.allowed_origins` | string list of exact origins | `[]` | `CHARTA_HTTP__ALLOWED_ORIGINS` | Origins accepted in the `Origin` header of unsafe requests, besides the site origin. Set it behind a TLS-terminating proxy, where the application sees `http`. |
| `http.cors.allowed_origins` | string list of exact origins | `[]` | `CHARTA_HTTP__CORS__ALLOWED_ORIGINS` | CORS is off when the list is empty. Wildcards are refused. |
| `http.trusted_proxies` | string list of IP addresses or CIDR ranges | `[]` | `CHARTA_HTTP__TRUSTED_PROXIES` | Peers whose `X-Forwarded-For` header is read to find the client address. The client address is used for throttling. |
| `http.api_docs.public` | bool | `false` | `CHARTA_HTTP__API_DOCS__PUBLIC` | `true` lets anyone reach the OpenAPI document and Swagger UI without authentication. See [API documentation](#api-documentation). |

`http.api.unauthenticated_local` (M1) is removed. Authentication replaces it. `config/charta.example.json` has the non-secret M2 keys; `app.secret_key` is never in a file.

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

### First user and login

The API needs authentication from M2 on ([ADR-025](docs/adr/ADR-025-identity-authentication-m2.md)). Set `CHARTA_APP__SECRET_KEY` first. `compose.yaml` does not set it: pass it to the containers that need it, and keep the value out of the repository.

```sh
# Generate a key (32 random bytes, base64). Store it outside the repository.
podman compose run --rm php85 php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'

# Export the key in this shell, then create the first user. Run it in a terminal:
# the password prompt turns echo off.
export CHARTA_APP__SECRET_KEY='<key from the previous command>'
podman compose run --rm -e CHARTA_APP__SECRET_KEY php85 php bin/charta user:create admin --email admin@example.com

# Log in (web service running). The response sets the session cookie and returns the CSRF token.
curl -si -H 'Content-Type: application/json' \
  -d '{"username":"admin","password":"<password>"}' \
  http://127.0.0.1:8080/api/v1/auth/login
```

- `user:create` reads the password from stdin. The password needs at least 12 characters. Without a password, the command prints a one-time reset token instead (valid for one hour).
- An unsafe request (`POST`, `PUT`, `PATCH`, `DELETE`) with the session cookie needs the `X-CSRF-Token` header and an `Origin` header that names the site, for example `http://127.0.0.1:8080`. A bearer token needs neither.
- Without a valid `CHARTA_APP__SECRET_KEY`, the CLI exits with 78 and HTTP answers 503, except `/healthz`.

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
| `content:publish <id> [--revision=<n>]` | Publishes the current revision, or revision `n`, of an item. The CLI acts as the operator. |
| `content:unpublish <id>` | Clears the published revision of an item. `409` `content.publish.not_published` when it is not published. |
| `user:create <username> [--email=<email>] [--display-name=<name>]` | Creates a user. Reads the password from stdin (terminal: echo off). With no password, prints a one-time reset token. Needs `CHARTA_APP__SECRET_KEY`. |
| `user:list` | Lists up to 1,000 users, ordered by username. |
| `user:show <username>` | Shows one user. |
| `user:disable <username>` | Disables a user. Ends their sessions and revokes their tokens. |
| `user:password:reset <username> [--set]` | Without `--set`, prints a one-time reset token (valid for one hour). With `--set`, reads the new password from stdin. Either way, it ends all sessions of the user. |
| `user:token:list <username>` | Lists the personal access tokens of a user. |
| `user:token:revoke <token-id>` | Revokes one personal access token. |
| `user:mfa:reset <username>` | Removes the TOTP secret and recovery codes of a user, and ends their sessions. Use it after losing `CHARTA_APP__SECRET_KEY`. |
| `user:role:grant <username> <role>` | Gives a role to a user. Idempotent. |
| `user:role:revoke <username> <role>` | Takes a role from a user. Idempotent. Refused for the last active `admin` (`identity.role.last_admin`). |
| `role:list` | Lists the roles and their permissions. |
| `role:permission:add <role> <permission>` | Grants a permission to a role. Refused for an unknown role or permission. |
| `role:permission:remove <role> <permission>` | Removes a permission from a role. |
| `audit:list [--owner] [--actor=<uuid>] [--resource-type] [--resource-id] [--action] [--from] [--to] [--limit] [--cursor]` | Prints audit rows as JSON lines; the last line is `{"nextCursor":...}`. Filters are the same as `GET /api/v1/audit`. |
| `identity:prune` | Deletes expired sessions, expired or used reset tokens and expired throttle counters. Live rows stay. |

The `content:*` commands (except `content:type:list`), `migrate`, `user:*`, `role:*`, `audit:list` and `identity:prune` need the database (see [Configuration keys (M1)](#configuration-keys-m1)). Input files are read with the strict JSON decoder and are limited to 4 MiB. Violation lines of a failed `content:*` call go to stderr. Output is tab-separated and localized through `CHARTA_LOCALE`, as for the other commands.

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

Accounts are recovered from the shell, not from the API ([ADR-025](../docs/adr/ADR-025-identity-authentication-m2.md) section 2):

- Lost password of an administrator: run `user:password:reset <username>`, then redeem the printed token with `POST /api/v1/auth/password-reset`. A reset token is valid for one hour.
- Lost `CHARTA_APP__SECRET_KEY`: sessions and tokens still work, but TOTP secrets cannot be decrypted. Run `user:mfa:reset <username>` for each affected user. Passwords are not affected.
- A disabled user is enabled again with `PATCH /api/v1/users/{id}` and `"status": "active"` (`identity.user.manage`). No CLI command does it. `user:show` shows the status.

### Extensions (M0)

An extension is one directory with a manifest: `extensions/<name>/module.json`. Only this level is scanned. Discovery reads the JSON manifest and never runs code from the extension. A new extension is `validated`. To use it, run `component:install <id>`, then `component:enable <id>`, and then the next HTTP request or CLI run boots it.

## Database and migrations

The database package is `packages/database` ([ADR-023](docs/adr/ADR-023-database-package-migrator.md)). It uses PostgreSQL 18 or later through PDO. A connection opens on first use. Transactions go through `run` (joins an open transaction) or `runWithRetry` (retries SQLSTATE `40001` and `40P01` only, outside a transaction). Identifiers are UUIDv7 (`symfony/uid`).

Migration files live in `<module root>/migrations/pgsql/`:

- Name: `<NNNN>_<name>.sql`. `NNNN` is four digits, starting at `0001`, with no gaps. `<name>` matches `[a-z0-9_]+`.
- Immutable after release. The migrator records a SHA-256 checksum of each applied file; a changed file fails with `database.migration.checksum_mismatch`. Make a fix in a new file.
- Directives in leading SQL comments: `-- charta:no-transaction` (one statement, runs outside a transaction) and `-- charta:destructive` (needs `--allow-destructive` and `--backup-verified`).
- Each normal file runs in one transaction together with its journal row. Journal table: `cv_core_migration`. A migrator takes a session advisory lock; a second concurrent run stops with `database.migration.locked`.
- Order: module dependencies first (`charta/core`, then `charta/identity`, then `charta/content`), then version.

Current migrations: `packages/identity/migrations/pgsql/0001_users.sql` to `0004_mfa.sql` (charta/identity, tables `cv_identity_*`) and `packages/content/migrations/pgsql/0001_create_content.sql` (charta/content). `charta/core` has none yet. Its journal table is created by the migrator.

```sh
# Show the state of each migration (exit 0 in every state).
podman compose run --rm php85 php bin/charta migrate:status

# Apply the pending migrations on the local development database.
podman compose run --rm php85 php bin/charta migrate
```

Run `migrate` only on a local or ephemeral database. Destructive migrations need a verified backup and a tested restore. See [Recovery](#recovery) for the state of a `started` no-transaction step.

## Local API

The content module ([ADR-024](docs/adr/ADR-024-content-module-m1.md) section 6) and the identity module ([ADR-025](docs/adr/ADR-025-identity-authentication-m2.md)) expose a JSON API under `/api/v1`.

- **Authentication.** Every operation needs a session cookie (`__Host-charta_session`, set by login) or a bearer token (`Authorization: Bearer cvpat_...`), except the public operations listed below. A request without credentials gets `401` `identity.auth.required`, also for unknown paths under `/api`. A request with both a cookie and a bearer token gets `400`.
- **Authorization is not implemented yet.** Roles and permissions per operation come with ADR-026. Until then, every active user can call every operation.
- **Public operations.** `POST /api/v1/auth/login`, `GET /api/v1/auth/session` and `POST /api/v1/auth/password-reset`. A session that waits for the second factor may also call `POST /api/v1/auth/mfa` and `POST /api/v1/auth/logout`.
- **Failures.** Wrong credentials and unknown users get the same `401` `identity.auth.invalid_credentials`. Too many failures give `429` `identity.auth.throttled` with `Retry-After`.
- **Operations.** Contract in `docs/api/openapi.json`; fragments in `packages/content/openapi/content.json` and `packages/identity/openapi/identity.json`.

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
| `POST /api/v1/contents/{id}/publish` | `content.publish` | `200` (needs `If-Match`; optional body `{"revision": n}`) |
| `POST /api/v1/contents/{id}/unpublish` | `content.unpublish` | `200` (needs `If-Match`) |
| `GET /api/v1/contents/{id}/preview[?revision=n]` | `content.preview` | `200` with `Cache-Control: private, no-store` |

- **Concurrency.** The `ETag` is the lock version in quotes (a new item has `"0"`). `POST .../revisions` and `DELETE` require `If-Match` with that value (`428` when missing, `412` `content.item.stale` when stale). Responses are `no-store`.
- **Pagination.** `limit` is 1 to 100 (default 20). `cursor` is opaque. Items are ordered by ID; revisions by number. A `null` next cursor marks the last page. The content type list is not paginated.
- **Errors.** Problem responses (`application/problem+json`) list field errors as JSON pointers with codes, never values. Examples: `422` `content.validation.failed`, `404` `content.item.not_found`, `409` `content.slug.conflict`, `415` `http.unsupported_media_type`, `413` for a body over the limit.
- **Runtime dependency.** None on `docs/`. The API builds its request-body schemas from the module fragments in `packages/*/openapi/*.json`, which ship with the code. The assembled document is built once per application instance (per process under php-fpm, per request for a fresh instance). A deployment does not need the `docs/` directory.

### Identity operations

| Method and path | Purpose |
| --- | --- |
| `POST /api/v1/auth/login` | Checks the password and starts a session. Public. Returns the CSRF token and `mfaRequired`. |
| `GET /api/v1/auth/session` | Describes the current session: user, CSRF token, `mfaRequired`, `mfaEnabled`. Public. |
| `POST /api/v1/auth/logout` | Ends the current session. |
| `POST /api/v1/auth/logout-all` | Ends all sessions of the user. |
| `POST /api/v1/auth/password` | Changes the password. Needs the current password; ends the other sessions. |
| `POST /api/v1/auth/password-reset` | Redeems a one-time reset token and sets a new password. Public. |
| `POST /api/v1/auth/mfa` | Completes a login that waits for the second factor (TOTP or recovery code). |
| `POST /api/v1/auth/mfa/totp` | Starts TOTP enrolment. |
| `POST /api/v1/auth/mfa/totp/confirm` | Confirms TOTP enrolment with a code. |
| `DELETE /api/v1/auth/mfa/totp` | Disables TOTP. |
| `POST /api/v1/auth/mfa/recovery-codes` | Generates new recovery codes. |
| `GET /api/v1/auth/tokens` | Lists the personal access tokens of the user. |
| `POST /api/v1/auth/tokens` | Creates a personal access token, shown once. Needs a session that signed in within 10 minutes. |
| `DELETE /api/v1/auth/tokens/{id}` | Revokes a personal access token of the user. Needs a session that signed in within 10 minutes. |
| `GET /api/v1/users` | Lists users with keyset paging (`limit` 1 to 200, default 50; opaque `cursor`); filters `status` and `q` (username prefix). Permission `identity.user.read`. |
| `POST /api/v1/users` | Creates a user and returns `201` with a one-time reset token (`resetToken`, `Cache-Control: no-store`). No password in the request. Permission `identity.user.manage`; `identity.role.manage` too when roles are given. |
| `GET /api/v1/users/{id}` | Reads one user. Permission `identity.user.read`. An unreadable user answers `404`. |
| `PATCH /api/v1/users/{id}` | Changes `displayName`, `email` or `status` (`active` or `disabled`). Disabling ends the sessions and revokes the tokens of the user. Permission `identity.user.manage`. |
| `POST /api/v1/users/{id}/password-reset` | Issues a one-time reset token and ends the sessions of the user (`201`). Permission `identity.user.manage`. |
| `PUT /api/v1/users/{id}/roles` | Replaces the roles of the user. Permission `identity.role.manage`. |
| `POST /api/v1/users/{id}/mfa/reset` | Removes the TOTP secret and recovery codes of the user, and ends its sessions. Permission `identity.user.manage`. |
| `GET /api/v1/users/{id}/tokens` | Lists the personal access tokens of the user. Permission `identity.token.manage`. |
| `DELETE /api/v1/users/{id}/tokens/{tokenId}` | Revokes one token of the user. Permission `identity.token.manage`. |
| `GET /api/v1/roles` | Lists the roles and permissions, as message keys (`labelKey`). Permission `identity.user.read`. |
| `GET /api/v1/audit` | Reads the merged audit log, with cursor paging. Permission `identity.audit.read`. |

Creating and revoking a token need a browser session, not a bearer token: a bearer request gets `403` `identity.auth.reauthentication_required`. A login with TOTP enabled returns `mfaRequired: true`, and the session accepts only the MFA step, logout and the public operations until the code is accepted.

### Roles, permissions and audit

Access is deny by default ([ADR-026](docs/adr/ADR-026-rbac-audit-m2.md)). A permission is a string `<module>.<resource>.<action>`. A role holds an explicit list of permissions; there are no wildcards and no superuser role. A user can hold several roles, and the effective permissions are their union. A permission that no active module declares is never granted. A `_own` permission applies only to resources that the user owns.

The four built-in roles, seeded by the migration `identity 0005_roles`:

| Role | Permissions |
| --- | --- |
| `reader` | `content.item.read` |
| `author` | reader, plus `content.item.create`, `content.item.update_own`, `content.draft.read_own`, `content.item.delete_own` |
| `editor` | author, plus `content.item.update`, `content.draft.read`, `content.item.delete`, `content.item.publish` |
| `admin` | editor, plus `identity.user.read`, `identity.user.manage`, `identity.role.manage`, `identity.token.manage`, `identity.audit.read` |

- Built-in roles can be changed with `role:permission:add` and `role:permission:remove`, but not deleted. A new permission from a later module is granted to no role until an administrator grants it.
- The last active `admin` cannot lose the role or be disabled (`identity.role.last_admin`, `409`).
- Denied requests get `403` `identity.access.denied`. A resource that the user may not read answers `404`, so that its existence is not revealed.
- Each change writes an audit row in the table of its owner (`cv_identity_audit`, `cv_content_audit`), in the same transaction as the change. A denial is recorded in its own transaction. Audit rows hold IDs, field names and state changes, never passwords, tokens or content bodies.
- Audit rows are read with `GET /api/v1/audit` (permission `identity.audit.read`; filters `owner`, `actorId`, `resourceType`, `resourceId`, `action`, `from`, `to`, `limit`, `cursor`) or with `audit:list`. Successful reads are not audited. Audit rows are never updated or deleted by the code. Retention is not implemented yet.

### Publishing and preview

Publishing is per item and per locale ([ADR-027](docs/adr/ADR-027-publishing-preview-m2.md)). An item is `draft` until a revision is published, `published` when the published revision is the current one, and `published_with_changes` when a newer revision exists.

- `POST /api/v1/contents/{id}/publish` sets the published revision to the current one, or to `revision` in the body. It needs `content.item.publish` and draft read. `POST .../unpublish` clears it. Both need `If-Match`.
- Readers with `content.item.read` see the published revision. Principals with draft read see the current revision.
- `GET /api/v1/contents/{id}/preview` shows the current revision, or `?revision=n`. It needs draft read and answers with `Cache-Control: private, no-store`. Anonymous preview is not available; shareable preview links come in M4.
- `delete_own` is refused once an item has been published, also after an unpublish.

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

The repository document covers `charta/core` (`packages/kernel/openapi/core.json`), `charta/content` (`packages/content/openapi/content.json`) and `charta/identity` (`packages/identity/openapi/identity.json`).

### API documentation

The running server serves the document and Swagger UI:

| Method and path | Content |
| --- | --- |
| `GET /api/openapi.json` | Deployment document: the core document plus the fragments of the active extensions. A failing extension fragment is left out and logged as `charta.openapi fragment rejected`; the document still serves. |
| `GET /api/docs` | Swagger UI page (`text/html`). |
| `GET /api/docs/swagger-ui-bundle.js`, `/api/docs/swagger-ui.css`, `/api/docs/swagger-initializer.js` | Page assets. |

- **Access.** The five paths need the permission `core.api_docs.read`. The built-in `admin` role has it (identity migration `0007`). Other roles get 403; anonymous requests get 401. To give it to another role, run `role:permission:add <role> core.api_docs.read`.
- **Public mode.** Set `http.api_docs.public` (`CHARTA_HTTP__API_DOCS__PUBLIC=true`) to make the five paths anonymous. The API description then becomes visible to anyone who can reach the server. Keep it `false` unless that is intended.
- **Swagger UI.** It stores no token, sends no request on its own (`tryItOutEnabled` is off), and does not call the public validator (`validatorUrl: null`). The page CSP allows scripts and styles only from the same origin (`style-src` also allows inline styles, which Swagger UI needs).
- **Third-party notice.** `packages/core/assets/swagger-ui/` holds unmodified files of `swagger-ui-dist` 5.36.0 (Apache-2.0). The bundled third-party licenses are in `swagger-ui-bundle.js.LICENSE.txt`; provenance and SHA-256 hashes are in that folder's `README.md`. `packages/core/assets/swagger-initializer.js` is project code.

## License

Apache License 2.0. See [LICENSE](LICENSE).
