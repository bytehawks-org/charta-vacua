# ADR-031: Data policy model, retention and account erasure (M3)

- **Status:** Proposed
- **Date:** 2026-12-18
- **Requirements:** R09, R17
- **Builds on:** [ADR-018](ADR-018-data-policy.md), [ADR-012](ADR-012-ownership-deletion.md), [ADR-025](ADR-025-identity-authentication-m2.md), [ADR-026](ADR-026-rbac-audit-m2.md), [ADR-028](ADR-028-jobs-scheduler-outbox-m3.md)

## Context

ADR-018 decides a data policy model (category, retention, erasure method, trigger), declarations in the manifest, privacy-protective defaults with audited overrides, erasure through jobs and the outbox, and pseudonymization of the person behind an author UUID. It leaves open the configuration format, the data subject export and the default periods. On 2026-12-18 the maintainer moved the data subject export (GDPR Art. 15 and 20) to M6.

## Decision

### 1. Declarations in the manifest

- The manifest gets an optional key `data`, a list of categories. A manifest that ships migrations (it owns tables) **must** have the key; an empty list states that the component stores no data worth a policy. This is the checkable form of the ADR-018 rule "a component that stores personal data without declaring it fails validation".
- A category: `id` (`<module>.<name>`, owner segment rule), `labelKey`, `personalData` (bool), `fields` (names of personal data fields, informative, for the record of processing), `retention` and `erasure`.
- `retention`: `{"kind": "forever"}`, `{"kind": "days", "days": n, "after": "<event>"}` where `after` names the column meaning (for example `ended`, `expired`, `created`, `finished`), or `{"kind": "account"}` (kept while the account exists, erased with it).
- `erasure`: `delete`, `pseudonymize`, `anonymize` or `keep` (with a `legalBasis` text key, shown to administrators).
- The manifest parser validates the structure (manifest version stays 1: the key is optional for components without migrations). Unknown keys inside a category are rejected.

### 2. Overrides

- A deployment overrides the retention days of a category with `bin/charta data-policy:set <category> --days=n` or `--forever`. Overrides are stored in `cv_core_data_policy` (owned by `charta/core`) and each change writes a row to `cv_core_audit` (ADR-028 section 4), so the change has an audit trail (ADR-018). A configuration file has no audit trail, so it is not used for this.
- An override may lengthen any period. It may shorten a period down to a floor declared by the category (`minDays`, optional), which protects security logs from a careless setting.
- `data-policy:list` shows every active category with its declared and effective rules; `GET /api/v1/data-policy` shows the same, with permission `core.data_policy.read` (admin). Changes through the API wait for the Studio (M4).

### 3. Retention runner

- Each category with `days` retention has a **purger**, registered in a registry `data_policy.purgers` by its owner: `purge(\DateTimeImmutable $cutoff, int $batchSize): int`. It deletes (or anonymizes) at most one batch in one transaction of its own owner, and returns the number of rows. The runner calls it until it returns less than a batch, with a time budget.
- The runner is the scheduled job `core.data_policy.retention` (daily, ADR-028) and the CLI command `data-policy:run [--dry-run]`. `--dry-run` counts and changes nothing.
- A category of an inactive module is skipped: its data waits until the module is active again, or is purged by the uninstall flow (M5).
- The existing `identity:prune` command stays as a shortcut; it calls the identity purgers.

### 4. Default categories and periods (M3)

| Category | Personal data | Retention (default) | Erasure | Floor |
| --- | --- | --- | --- | --- |
| `identity.user` | yes | account | pseudonymize (section 5) | — |
| `identity.session` | yes (address, user agent) | 30 days after end or expiry | delete | 1 |
| `identity.password_reset_token` | no (hash) | 7 days after expiry or use | delete | 1 |
| `identity.access_token` | no (hash, label) | 90 days after expiry or revocation | delete | 1 |
| `identity.throttle` | yes (keyed hash of address) | 1 day after the window | delete | — |
| `identity.audit` | yes (actor UUID, address hash) | 365 days after creation | delete | 90 |
| `content.audit`, `media.audit`, `taxonomy.audit`, `core.audit` | yes (actor UUID) | 365 days after creation | delete | 90 |
| `content.item`, `content.revision` | yes (author UUID) | forever | keep (UUID pseudonymized by section 5) | — |
| `media.item` | possible (EXIF, owner UUID) | forever | keep (owner pseudonymized) | — |
| `core.job` | possible (payload IDs) | 30 days after finish | delete | 1 |
| `<module>.outbox` | no (IDs) | 7 days after dispatch | delete | 1 |

The 365-day audit default balances GDPR minimization and the investigation needs of a security incident (NIS2 incident handling). Operators who need a longer period set it with `data-policy:set`. Audit rows are deleted by the runner with the runtime database role in M3; the hardened profile (M6) moves this to a maintenance role, because the runtime role loses `DELETE` on audit tables (ADR-026).

### 5. Account erasure

- `POST /api/v1/users/{id}/erase` (permission `identity.user.manage`, recent authentication, body `{"confirm": "<username>"}`) and `bin/charta user:erase <id> --confirm=<username>`. It is irreversible.
- In one identity transaction: the user row is kept as a pseudonymous anchor (its UUID stays valid for revisions, media and audit), `username` becomes `erased-<first 12 hex digits of the UUID>`, email, display name, password hash and MFA secrets are cleared, status becomes `erased` (a new status value; it cannot log in and cannot be re-enabled), sessions, tokens, reset tokens, recovery codes and role assignments are deleted. The last-admin guard applies. The audit row records the erasure with the actor and the target UUID only.
- The same transaction writes the outbox event `identity.user.erased`. Modules that hold personal data keyed by the user subscribe; in M3 no core module needs to (they store only the UUID), so the event exists for extensions.
- Self-service erasure ("delete my account") and the data subject export wait for M6.

## Options considered

| Option | Pros | Cons |
| --- | --- | --- |
| Overrides in a core table, changed by audited command (chosen) | Audit trail, no restart | One more table and command |
| Overrides in `config/charta.json` | Familiar, versionable | No audit trail; ADR-018 requires one |
| Delete the user row on erasure | Simplest erasure | Breaks every UUID reference (revisions, audit); ADR-018 chose pseudonymization |
| Hard-coded periods without overrides | KISS | Deployments have different legal obligations |

## Consequences

- Every core manifest with migrations gets a `data` section in M3; an extension with migrations must declare one from M3 on, or it fails manifest validation (the extension is quarantined, ADR-003).
- Audit rows older than the period disappear unless an operator lengthens it.
- `identity.user.status` gets the value `erased` (forward migration).

## Security and privacy

- Defaults minimize: sessions, throttles and finished jobs leave within days. Overrides and erasures are audited.
- Erasure removes credentials and contact data at once; the UUID keeps the integrity of revisions and audit without identifying the person beyond the records the deployment keeps elsewhere.
- Personal data inside content text and image metadata is not erased automatically (ADR-018: editorial process). The README documents this for operators.

## Tests

Manifest validation (missing `data` with migrations, unknown keys, bad retention); override floor and audit row; runner batches, time budget, dry run, inactive module skipped; each purger deletes only rows past the cutoff (boundary tests with a fixed clock); account erasure clears every listed field, deletes credentials, keeps the UUID, refuses the last admin, writes the outbox event, and the erased user cannot log in or be re-enabled; authorization matrix rows.

## Open points

- Data subject export (Art. 15 and 20) and self-service erasure (M6).
- Maintenance database role for audit purging (M6).

## Maintainer approval

Pending.
