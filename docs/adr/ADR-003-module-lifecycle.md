# ADR-003: Module and extension lifecycle

- **Status:** Accepted (partial)
- **Date:** 2026-12-13
- **Requirements:** R03, R09

## Context

Modules, plugins, themes and custom functions share one registry and one lifecycle. Foundation v0.2 described a one-way sequence (discovered → validated → installed → enabled → disabled → uninstalled). The Kernel specification allowed more transitions. Neither document defined error or incompatibility states. The maintainer requires that a component can be enabled and disabled, and installed and uninstalled, in both directions, and that an error or an incompatibility in a non-core component never breaks the application.

## Decision

### States

| State | Meaning | Contributes at runtime |
| --- | --- | --- |
| Discovered | Package found on disk. No code executed. | No |
| Rejected | Manifest invalid, ID collision or integrity check failed. | No |
| Validated | Manifest, dependencies and compatibility verified. No code executed. | No |
| Installed | Migrations applied, install hook (if any) completed. | No |
| Enabled | Registered and booted. | Yes |
| Disabled | Installed, data kept, not registered. | No |
| Incompatible | Installed, but its declared requirements no longer match the core or a dependency. | No |
| Failed | Install, upgrade, register or boot raised an error. Quarantined. | No |
| Uninstalled | Code removed or deregistered; data kept unless purged. | No |

### Transitions

```mermaid
stateDiagram-v2
  [*] --> Discovered
  Discovered --> Validated
  Discovered --> Rejected
  Rejected --> Discovered: package replaced
  Validated --> Installed
  Installed --> Enabled
  Enabled --> Disabled
  Disabled --> Enabled
  Installed --> Uninstalled
  Disabled --> Uninstalled
  Uninstalled --> Installed: reinstall
  Enabled --> Incompatible: core or dependency changed
  Incompatible --> Enabled: compatible version installed
  Incompatible --> Disabled
  Validated --> Failed: install error
  Enabled --> Failed: register or boot error
  Failed --> Disabled: acknowledged by admin
  Failed --> Enabled: retry after fix
  Uninstalled --> [*]
```

Upgrade is a controlled operation on an Installed, Enabled, Disabled or Incompatible component. It does not create a new lasting state.

### Fault isolation rules

1. The kernel boots core modules first. A core module failure is fatal and the kernel enters the administrative recovery mode. It never serves a partial application.
2. For a non-core component, the kernel catches every `\Throwable` thrown during register or boot. It marks the component **Failed**, rolls back its registry contributions, logs the error with a stable code, and continues the boot without it.
3. Components that depend on a Failed, Disabled or Incompatible component are suspended. They are not booted, and the reason is reported.
4. PHP fatal errors that cannot be caught (for example memory exhaustion) are handled by a shutdown handler, with a per-attempt boot marker as fallback for crashes that skip shutdown functions. A component that caused such a failure is quarantined as Failed on the next request. This is the same idea as the WordPress recovery mode. Mechanism refined by [ADR-020](ADR-020-kernel-contracts-m0.md) §6, because a single marker misfires under concurrent PHP-FPM requests.
5. Compatibility is checked before every boot against the installed core version. The check reads declared requirements only and executes no code. A mismatch sets **Incompatible**.
6. Install and upgrade run under an exclusive administrative lock. A failed upgrade restores the previous code version (atomic directory swap, see ADR-008), sets **Failed**, and never leaves a half-applied package enabled. Schema recovery follows ADR-004.
7. The admin UI and the CLI show the state, the reason and the error code. The CLI can disable any non-core component before the normal boot.
8. Uninstall keeps data. Purge is a separate, explicit and authorized operation (see ADR-012).

### Manifest

The manifest is a JSON file (`extension.json` for extensions, `module.json` for modules). There is no YAML. Its schema is published and versioned. Discovery validates it without executing package code.

## Consequences

- Every state change is persisted, audited and reversible except purge.
- Tests cover every transition, every failure path and the boot marker recovery.

## Open points

- Final manifest JSON schema and file name (with ADR-008).
- Signatures of the module contracts (`ModuleInterface`, registration and context ports).
- Notification of admins when a component is quarantined.
