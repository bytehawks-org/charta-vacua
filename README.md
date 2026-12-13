# charta-vacua
Charta Vacua: an experimental open-source CMS framework. Inspired by WordPress. Designed for decades to come.

Status: Early development (milestone M0). Not usable yet.

## Kernel

The kernel (`packages/kernel/src`) is a library. It has no HTTP or CLI entrypoint and no composition root yet, so it runs only under tests. Implemented in M0 ([ADR-020](docs/adr/ADR-020-kernel-contracts-m0.md)):

- **Errors:** `ErrorCode` enums and `KernelException`, with stable codes such as `kernel.container.circular_dependency`.
- **Container:** PSR-11 container with singleton, request and transient scopes. Explicit factories only; no autowiring.
- **Manifests:** `module.json` version 1, parsed with strict JSON. Only `kind: module` is accepted. Discovery and dependency resolution never execute module code.
- **Lifecycle:** component states in a JSON store under a state directory that the caller provides. A failing non-core component is marked Failed and boot continues without it. A failing core component stops the boot with `kernel.lifecycle.core_failed`.

## Documentation

- [Foundation v0.3](docs/CHARTA-VACUA-FOUNDATION-v0.3.md): requirements and architecture.
- [ADR index](docs/adr/README.md): architecture decisions and their status.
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

- Environment values are parsed strictly. `Bool` accepts `true`, `false`, `1` and `0`. `Int` accepts only canonical decimal integers. `StringList` expects a JSON array of strings. A string value can be empty.
- An unknown key in the JSON file is an error. An unknown `CHARTA_*` variable is ignored, because the environment is shared with other tools.
- All violations are collected and reported together, with stable codes under `kernel.config.*` (for example `kernel.config.type_mismatch`). Errors include the key and source, never the value.

## License

Apache License 2.0. See [LICENSE](LICENSE).
