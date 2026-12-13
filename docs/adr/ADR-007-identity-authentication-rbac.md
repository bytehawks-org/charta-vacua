# ADR-007: Identity, authentication and RBAC

- **Status:** Accepted (partial)
- **Date:** 2026-12-13
- **Requirements:** R11, R12

## Decision

- Native application RBAC: users, roles, atomic namespaced permissions and assignments. Deny by default. Checks on the server, per resource and action.
- Initial editorial roles (admin, editor, author, reader) are proposed and configurable. Extensions register namespaced permissions and cannot assign them to themselves.
- Local authentication stores passwords with `password_hash` and `password_verify`, preferably Argon2id. Password reset uses single-use tokens that expire. Sessions are revocable, and login is rate limited.
- SSO uses OpenID Connect (Authorization Code + PKCE) and SAML 2.0 through maintained libraries. Charta Vacua is the relying party or service provider. The project never implements these protocols itself.
- External identities are linked by the stable issuer and subject pair, never by email alone. The mapping from groups to roles is explicit, and it never escalates privileges implicitly.
- A protected local emergency administrator account exists.

## Open points

- Choice of the OIDC and SAML libraries (needs a dependency review).
- Session storage and lifetime, logout and revocation semantics, MFA.
- Threat model for identity (M0).
