# ADR-025: Local identity, authentication and sessions (M2)

- **Status:** Proposed
- **Date:** 2026-12-15
- **Requirements:** R11, R12
- **Refines:** [ADR-007](ADR-007-identity-authentication-rbac.md) open points "session storage and lifetime, logout and revocation semantics, MFA"

## Context

M2 makes the API exposable (Foundation §12). It needs local accounts, authentication and sessions before RBAC (ADR-026) and publishing (ADR-027) can protect anything. SSO is post-1.0 (ADR-007). The maintainer decided on 2026-12-15: cookie sessions for browsers plus personal access tokens for scripts, no JWT, and TOTP MFA in M2. The threat model lists the controls TM-08 to TM-14 and TM-18 for M2.

## Decision

### 1. Module

A new core module `charta/identity` in `packages/identity` owns users, credentials, sessions, tokens and MFA data (tables `cv_identity_*`). It publishes two contracts to other modules: `Authenticator` (request → principal or anonymous) and the `Authorizer` of ADR-026. Other modules store user IDs as UUIDs without foreign keys (ADR-012).

### 2. Accounts

- `cv_identity_user`: `id uuid`, `username` (unique, lowercase, `[a-z0-9._-]{3,64}`), `email` (unique, optional), `display_name`, `status` (`active` or `disabled`), `password_hash`, `password_changed_at`, `created_at`, `updated_at`, `last_login_at`.
- Passwords are hashed with `password_hash()` and `PASSWORD_ARGON2ID`. The cost parameters come from configuration (`identity.password.argon2`). A login rehashes the password when `password_needs_rehash()` says so.
- Policy: at least 12 characters, at most 1,024 bytes (to bound hashing cost), no composition rules, and the password must differ from the username. This follows NIST SP 800-63B.
- **Emergency administrator.** The CLI (`user:create`, `user:role:grant`, `user:password:reset`, `user:mfa:reset`, `user:disable`) works without the API. Shell access to the server is the trust boundary (TB3). There is no hidden default account.
- **Password reset** in M2 has no email, because mail delivery comes with jobs in M3. An administrator (API) or the operator (CLI) issues a one-time reset token, valid for one hour and stored as a hash. The user redeems it with `POST /api/v1/auth/password-reset`. A reset revokes all sessions of the user.

### 3. Browser sessions

- Login (`POST /api/v1/auth/login`) checks the credentials. It then creates a session with a new random token (32 bytes, base64url). Only the SHA-256 hash of the token is stored (`cv_identity_session`). The hash is enough, because the token has full entropy.
- The cookie is `__Host-charta_session`: `Secure`, `HttpOnly`, `SameSite=Lax`, `Path=/`, no `Domain`.
- Lifetime: idle timeout 30 minutes, absolute lifetime 12 hours, both configurable. A request after expiry gets 401 `identity.session.expired`.
- The session is rotated (new token, old row deleted) on login, after the MFA step and after a password change.
- `POST /api/v1/auth/logout` deletes the session. `POST /api/v1/auth/logout-all` deletes all sessions of the user. Disabling a user deletes their sessions and revokes their tokens.

### 4. CSRF and CORS

- Every unsafe request (`POST`, `PUT`, `PATCH`, `DELETE`) authenticated by the session cookie needs:
  - an `X-CSRF-Token` header equal to the session's CSRF token (synchronizer token; returned by login and by `GET /api/v1/auth/session`);
  - an `Origin` header that equals the site origin or one of `http.allowed_origins`.
  A failure gives 403 `identity.csrf.failed`.
- Requests authenticated by a bearer token need no CSRF token. A request that carries both a session cookie and a bearer token is rejected with 400, because that combination is ambiguous.
- CORS is off by default. The recommended deployment serves Studio and the API on the same origin through the reverse proxy. `http.cors.allowed_origins` allows exact origins only, never `*` with credentials.

### 5. Personal access tokens

- Format `cvpat_<43 base64url characters>`. The first 12 characters are stored in clear for identification. The full token is stored as a SHA-256 hash.
- Each token has a name, an expiry (required, default 90 days, at most 365) and an optional list of permissions. The effective permissions are the intersection of the token's list and the user's current permissions, so removing a role also restricts the user's tokens.
- A token is created and revoked only through a browser session that authenticated in the last 10 minutes (and passed MFA when MFA is enabled). It is shown once.
- `Authorization: Bearer cvpat_...`. `last_used_at` is updated at most once per minute.

### 6. MFA (TOTP)

- RFC 6238 TOTP with `spomky-labs/otphp` (MIT, 11.x, at a version that includes the 2026 security fix; reviewed in the dependency check of the implementation task). SHA-1, 6 digits and 30-second periods, for authenticator app compatibility. One step of clock skew is allowed. A code is accepted once only (replay protection by the last accepted time step).
- The TOTP secret is stored encrypted with libsodium `crypto_secretbox` (native `ext-sodium`) under the application key `app.secret_key` (32 bytes, base64, from the environment only). The ciphertext carries a key identifier, so that the key can be rotated later.
- Ten recovery codes are generated at enrolment, stored with `password_hash()`, shown once, and each is valid once.
- Login with MFA enabled first returns `mfaRequired` with a pending session that only allows `POST /api/v1/auth/mfa`. MFA is optional per user. `identity.mfa.required_roles` (default `["admin"]`) makes it mandatory for those roles: such a user must enrol before any other operation.

### 7. Throttling and enumeration

- Failed logins are counted per account and per client address in `cv_identity_throttle`. The client address is stored as an HMAC with `app.secret_key`, never in clear. Limits: 5 failures per account and 20 per address in 15 minutes. After that, attempts get 429 `identity.auth.throttled` with `Retry-After` until the window ends.
- An unknown user and a wrong password give the same 401 `identity.auth.invalid_credentials`. For an unknown user, the code runs a dummy Argon2id verification, so that timing does not reveal which usernames exist.
- The same counters protect `POST /auth/mfa` and `POST /auth/password-reset`.

### 8. Exposure

- After M2, every `/api/v1` operation requires an authenticated principal, except login, MFA, password reset and `GET /auth/session`. Public delivery without authentication is an M4 subject.
- The M1 guard flag `http.api.unauthenticated_local` is removed when authentication is in place.
- The client address used for throttling is the TCP peer address. `http.trusted_proxies` (exact addresses or CIDR ranges) lets the application read `X-Forwarded-For` only from those proxies.

### 9. Configuration

`app.secret_key`, `identity.password.argon2`, `identity.session.idle_minutes`, `identity.session.absolute_hours`, `identity.mfa.required_roles`, `identity.token.max_days`, `http.allowed_origins`, `http.cors.allowed_origins` and `http.trusted_proxies`. `app.secret_key` is required as soon as `charta/identity` is active. A missing or short key fails with the configuration error path.

## Options considered

| Option | Pros | Cons |
| --- | --- | --- |
| **Cookie session + PAT (chosen)** | HttpOnly cookie is out of reach of page scripts; server-side revocation; tokens for scripts | CSRF protection needed |
| Bearer tokens only | No CSRF | Token readable by page scripts (XSS) |
| JWT | Stateless | Revocation needs a denylist; key management; easy to misuse |
| MFA in M6 | Smaller M2 | Administrator accounts without a second factor while the API is exposable |
| WebAuthn first | Phishing-resistant | Larger scope; better added after TOTP |

## Consequences

- New core module `charta/identity`, one new dependency (`spomky-labs/otphp` with its small dependency graph, reviewed in the task), and the new required secret `app.secret_key`.
- `charta/content` depends on `charta/identity` for the principal and the authorizer.

## Security and privacy implications

- Personal data stored: username, email, display name, last login time. They are declared as personal data of `charta/identity` for the data policy (ADR-018, M3). Client addresses are only stored as HMACs with a 15-minute window.
- Secrets in logs: never passwords, tokens, TOTP codes, recovery codes, CSRF tokens or the secret key. Tests check the error contexts.
- Threat model controls implemented: TM-08 (with ADR-026), TM-09, TM-10, TM-11, TM-18.

## Migration and recovery

New tables only. Lost administrator access is recovered with the CLI. A lost `app.secret_key` makes TOTP secrets unreadable: the operator resets MFA for the affected users (`user:mfa:reset`). It does not affect passwords or tokens.

## Tests

Password hashing and rehash; policy limits; login success and failure with identical responses and comparable timing; throttling per account and address with `Retry-After`; session cookie attributes; idle and absolute expiry; rotation on login, MFA and password change; logout and logout-all; CSRF on every unsafe method, including a missing header, a wrong token and a wrong `Origin`; cookie plus bearer rejected; token creation only with recent authentication; token expiry, revocation and permission intersection; TOTP enrolment, skew, replay rejection, recovery codes used once; secret encryption and the key identifier; trusted proxy handling; CLI emergency commands; no secret in any error context.

## Open points

- Key rotation procedure for `app.secret_key` (the key identifier is ready).
- Email-based password reset (M3, with mail delivery).
- WebAuthn and passkeys (after M2).
