# Roadmap

The milestones toward 1.0 are defined in the [Foundation, section 12](docs/CHARTA-VACUA-FOUNDATION-v0.3.md#12-incremental-roadmap-and-definition-of-done). The roadmap is not a time estimate.

## Milestones

- M0 Foundation: complete (2026-12-13).
- M1 Content slice: complete (2026-12-15, declared by the maintainer). Follow-up debt fixed in the first M2 epic.
- M2 Identity and publishing: complete (2026-12-18). Known gap against the Foundation deliverable: Swagger UI and the served OpenAPI document (`/api/openapi.json`, `/api/docs`, ADR-010, TM-14) are not implemented.

## MVP criteria

To be declared by the maintainer.

## Postponed items

Approved goals that are outside the path to 1.0. Each one needs its own RFC or ADR before implementation.

| Item | Reference | Status | Date |
| --- | --- | --- | --- |
| Hosted CI (replaces the local podman matrix as the gate) | ADR-001 | to-do | 2026-12-13 |
| MySQL 9.7 LTS adapter and CI | ADR-001, ADR-011 | to-do | 2026-12-13 |
| MariaDB 12.3 LTS adapter and CI | ADR-001, ADR-011 | to-do | 2026-12-13 |
| Logical portability between engines (six directions) | ADR-004, Database spec §9 | to-do | 2026-12-13 |
| Full Site Visual Editor | ADR-014, R05 | to-do | 2026-12-13 |
| NATS JetStream queue adapter | ADR-017 | to-do | 2026-12-13 |
| Multisite and multitenant (only after a stable 1.0) | ADR-005, R07 | to-do | 2026-12-13 |
| OIDC and SAML SSO | ADR-007, R12 | to-do | 2026-12-13 |
| Out-of-process untrusted extensions | ADR-008 | to-do | 2026-12-13 |
| Remote extension catalog with signed packages | ADR-008 | to-do | 2026-12-13 |
