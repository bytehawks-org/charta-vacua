# ADR-012: Data ownership, foreign keys and deletion

- **Status:** Accepted (partial)
- **Date:** 2026-12-13
- **Requirements:** R09

## Context

The draft specifications asked for two things that conflict: separate database roles for core and extensions, and cross-owner cleanup "in the same transaction". Separate roles need separate connections, and two connections cannot share a transaction. The maintainer clarified the intent. There is one shared database. Non-core components get the strongest isolation possible: for example, a plugin for extended user profiles stores its data in its own tables and never works on core tables.

## Decision

### Ownership

- **One shared database per installation.** Every table has one registered owner: the core, an official module or an extension. The migrator, not the plugin, controls the ownership registry.
- Naming: `cv_<module>_<entity>` for core and modules. Extensions use a dedicated prefix derived from their namespaced ID, with collision and length checks.
- An extension never adds columns, indexes, triggers or grants to tables it does not own, and never reads or writes them directly. It reaches core data only through authorized application contracts. It stores its own data in its own tables (for example `ext_<vendor>_<name>_profile`), referencing core entities by UUID.

### Transactions across owners

- **A transaction never spans owners.** Each owner keeps its own invariants inside its own transactions.
- Cross-owner consistency is eventual. The core commits its change and records a lifecycle event in a transactional outbox, in the same transaction. Extensions consume the event and run idempotent cleanup (detach, anonymize or purge, according to ADR-018).
- Because no shared transaction exists, both deployment profiles work the same way:

| Profile | Database roles | Isolation |
| --- | --- | --- |
| Standard (shared hosting) | One runtime role for core and extensions | Enforced by contracts and the migrator; in-process code is trusted |
| Hardened | Separate runtime roles per owner, separate migrator role | Enforced also by database grants |

### Foreign keys

- Foreign keys inside one owner are allowed and recommended.
- There are no foreign keys from core tables to extension tables.
- Extension-to-core references are logical (UUID), validated through application services. A physical cross-owner foreign key is an exception that needs its own ADR, is created and managed by the core, and must never block or cascade a core deletion.

### Deletion

- Each entity defines its deletion semantics: hard delete, soft delete (tombstone), retention, privacy erasure.
- An extension cannot veto or block a core deletion indefinitely.
- A reconciliation job detects and reports orphaned logical references.
- Uninstall keeps extension data. Purge is explicit, authorized and audited.

## Consequences

- No dependency on cross-connection or XA transactions.
- Extensions must handle a referenced core entity disappearing at any time.

## Tests

Ownership violations through the migrator and API, uninstall and purge, concurrent create and delete races, outbox delivery retries, reconciliation, and grants in the hardened profile.

## Open points

- Extension table prefix format and maximum identifier length.
- Outbox table schema and delivery guarantees (with ADR-017).
