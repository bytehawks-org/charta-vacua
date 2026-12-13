# ADR-001: Runtime baselines and database engine scope

- **Status:** Accepted
- **Date:** 2026-12-13
- **Requirements:** R02

## Context

Foundation v0.2 set the minimums to PHP 8.4+, PostgreSQL 16+, MySQL 8+ and MariaDB 11+. These ranges were too broad. MySQL 8.0 reached end of life in April 2026. The MariaDB 11.0–11.3 short-term releases are out of support. The maintainer chose to start from the current long-term releases, and to start with one database engine only.

Release facts on 2026-12-13:

| Component | Current releases | Support |
| --- | --- | --- |
| PHP | 8.5 (Nov 2025), 8.6 (19 Nov 2026) | 8.5 security fixes until 31 Dec 2029; 8.6 until 31 Dec 2030 |
| PostgreSQL | 18 (Sep 2025), 19 (19 Nov 2026) | 5 years per major: 18 until Nov 2030, 19 until Nov 2031 |
| MySQL | 9.7 LTS (Apr 2026) | LTS line |
| MariaDB | 12.3 LTS (May 2026) | Community support until Jun 2029 |

PHP and PostgreSQL have no LTS lines. The newest majors came out three weeks before this decision, and tools and hosting may lag behind them.

## Options considered

1. Newest majors as minimums (PHP 8.6, PostgreSQL 19): longest support window, but a higher risk of tool and hosting lag at the start.
2. **Previous mature majors as minimums, newest majors in CI (PHP 8.5, PostgreSQL 18):** mature tools, support until 2029–2030.
3. Keep the old minimums: rejected, because they include releases that are already out of support.

## Decision

- **PHP 8.5** is the minimum. CI runs on 8.5 and 8.6.
- **PostgreSQL 18** is the minimum and the only supported engine until 1.0. CI runs on 18 and 19.
- **MySQL 9.7 LTS** and **MariaDB 12.3 LTS** are target engines on the post-1.0 roadmap. The design must stay portable to them (see ADR-004 and ADR-011), but no adapter, CI job or support claim exists before that milestone.
- A newer minor or major release is supported only after the CI matrix passes on it.
- Until hosted CI is introduced, the matrix runs locally in dedicated podman containers (`compose.yaml`).

## Consequences

- PostgreSQL-specific features are allowed when they sit behind an infrastructure adapter and a declared capability. Domain and application code stays engine-neutral.
- Code must not depend on features that MySQL 9.7 or MariaDB 12.3 cannot express with equivalent invariants, unless a capability and an alternative strategy are documented.
- The baseline is reviewed at least once a year and before each major release. A baseline raise is a documented breaking change.

## Security and portability implications

Releases without security support are never recommended for production. The support matrix in the documentation lists the exact tested versions.

## Tests

CI matrix: PHP {8.5, 8.6} × PostgreSQL {18, 19}, on real engine instances with exact versions recorded.

## Open points

- Upgrade policy and timing for future baseline raises (with ADR-009).
