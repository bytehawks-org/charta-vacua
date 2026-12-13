# ADR-018: Data retention and privacy policy model

- **Status:** Accepted (partial)
- **Date:** 2026-12-13
- **Requirements:** R17

## Context

Revisions are immutable and audit logs are required. Users also have rights such as erasure under the GDPR (Art. 17) and storage limitation (Art. 5(1)(e)). The right policy depends on how a deployment uses the system: a public blog, an intranet or a regulated publisher. The maintainer requires a configurable policy model instead of one fixed rule.

## Decision

- A **data policy model** declares, for each data category, which rules apply:

| Element | Examples |
| --- | --- |
| Category | user account, author reference in revisions, audit log entry, session, media, extension data |
| Retention | keep forever, keep N days, keep until a condition |
| Erasure method | delete, pseudonymize, anonymize, keep with legal basis |
| Trigger | user request, account deletion, retention expiry, admin action |

- Modules and extensions declare their data categories and personal data fields in their manifest. A component that stores personal data without declaring it fails validation.
- The core ships privacy-protective defaults. Deployments override them through configuration with an audit trail.
- Erasure runs through the job system (ADR-017) and the outbox (ADR-012), so that extensions apply the same policy to their own data.
- **Immutable revisions and erasure:** a revision references its author by a UUID. Erasure pseudonymizes the person behind the UUID and does not rewrite the revision. Personal data inside content text is handled by an editorial process, not automatically.
- Audit logs contain no secrets and only the personal data they need. They have their own retention.

## Open points

- Policy configuration format and validation.
- Data subject export (GDPR Art. 15 and 20).
- Default retention periods.
