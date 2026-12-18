# ADR-025: Local identity, authentication and sessions (M2)

- **Status:** Accepted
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

## Implementation notes (M2)

- **Code and migrations.** `packages/identity` (module `charta/identity`, core, loaded before `charta/content`). Migrations `0001_users` to `0004_mfa` create `cv_identity_user`, `cv_identity_password_reset`, `cv_identity_session`, `cv_identity_throttle`, `cv_identity_token`, `cv_identity_mfa_totp` and `cv_identity_recovery_code`. The tables are new; no existing table changed.
- **Secret key.** The environment variable is `CHARTA_APP__SECRET_KEY` (the loader rule of the README). `app.secret_key` is env-only: a value in the JSON file fails with `kernel.config.env_only`. It must be base64 of exactly 32 bytes. Every command that loads settings needs it, including `migrate` and `user:*`. Subkeys (`SecretKey::derive()`) separate the uses: the throttle HMAC and the TOTP cipher.
- **Reset tokens.** No HTTP endpoint issues a reset token. The operator issues one from the CLI (`user:password:reset <username>` without `--set`, or `user:create` without a password on stdin). Email delivery is M3. The token is valid for one hour (`ResetTokens::LIFETIME_SECONDS`). Issuing a new token does not invalidate earlier unused tokens.
- **Throttling.** Four scopes (`ThrottleScope`), each a fixed 15-minute window that starts with the first failure. Login: 5 failures per account and 20 per address. MFA (`mfa` scope, keyed by account): 5. Password reset (`reset` scope, keyed by address only): 10. Keys are HMACs, so no address or username is stored in clear. The reset endpoint does not use the login counters.
- **Sessions.** Token format: 32 random bytes, base64url, 43 characters. Only the SHA-256 hash is stored. The last-activity time is written at most once per 60 seconds (`SessionService::TOUCH_INTERVAL`). Rotation deletes the old row in the same transaction. On a password change, the other sessions are deleted and the current session is rotated. A password set by the operator or a password reset deletes all sessions, with no rotation. The MFA reset command also deletes all sessions of the user.
- **Public operations.** Anonymous: `POST /api/v1/auth/login`, `GET /api/v1/auth/session`, `POST /api/v1/auth/password-reset`. A session in the MFA step may also call `POST /api/v1/auth/mfa` and `POST /api/v1/auth/logout`. The list is literal (`PublicOperations`), so an unknown path under `/api` also returns 401.
- **Origin.** An unsafe request without an `Origin` header is allowed on a public operation and refused (403) on an authenticated one.
- **Tokens.** The format is `cvpat_` plus 43 base64url characters; the stored prefix is the first 12 characters. The default expiry is 90 days (`AccessTokenService::DEFAULT_DAYS`); `identity.token.max_days` (default 365, maximum 365) limits it. Token creation and revocation need a session that authenticated within 10 minutes. A bearer request for these operations gets 403 `identity.auth.reauthentication_required`. Disabling a user sets `revoked_at` on the user's tokens. A password change or reset leaves the tokens valid. Pruning does not remove expired or revoked token rows.
- **Permissions on tokens.** A token stores a permission list that is checked by format only. The intersection with the user's current permissions is not implemented yet: it belongs to the authorization work of ADR-026 (E15). Until then, the list has no effect.
- **TOTP.** Parameters: HMAC-SHA-1, 6 digits, 30-second steps, one step of skew each way. `spomky-labs/otphp` only computes the code and the URI. Step matching and replay protection (a conditional update of `last_used_step`) are in this package. The key identifier is stored in the column `key_id`, beside the ciphertext, not inside it. The secret is encrypted with `crypto_secretbox`, under a subkey of `app.secret_key`.
- **Recovery codes.** Ten codes, hashed with `password_hash()` (Argon2id, the same options as passwords). Each code is marked used with a conditional update. Verifying a code can run up to ten Argon2id checks.
- **MFA enforcement.** `identity.mfa.required_roles` (default `["admin"]`) is validated only. Enforcement needs roles, which come with ADR-026 (E15). A session opened before MFA enrolment stays active. `mfaSatisfied` is a property of the session state.
- **Not implemented from this ADR.** The `Authorizer` contract and `user:role:grant` (section 2) belong to ADR-026. The email-based reset is M3. The key rotation procedure is open (section "Open points").
- **Dependencies.** `ext-sodium` is required in `composer.json`. `spomky-labs/otphp` 11.6.0 (MIT) brings `paragonie/constant_time_encoding`, `psr/clock` and `symfony/deprecation-contracts` (all MIT).
- **Known limits.** `user:list` shows at most 1,000 users. The token list returns at most 500 non-revoked tokens, without paging. The `CredentialRevoker` for the module is `StoredCredentialRevoker`. `Login` records the last-login time at the password step, before MFA. The client address for throttling is the TCP peer unless `http.trusted_proxies` matches. The cookie has no `Max-Age`, so it is a session cookie. `Secure` needs HTTPS or `localhost`.

### Update after E15 (ADR-026 and ADR-027)

These items were open in the notes above and are now implemented. The ADR text in the sections above is unchanged.

- **MFA enforcement.** `identity.mfa.required_roles` is enforced (`MfaEnrolmentPolicy`, `AuthenticationMiddleware`). A principal that holds a listed role and has no confirmed TOTP gets 403 `identity.mfa.enrolment_required` on every operation except the enrolment operations, `GET /api/v1/auth/session`, logout and password change (`PublicOperations::MFA_ENROLMENT`). A token principal of such a user is blocked too.
- **Token permissions.** A token's permission list is intersected with the current permissions of its user (`RbacAuthorizer`). A token cannot exceed its user, and a change of the user's roles takes effect at once.
- **Reset tokens over the API.** The operator can still issue a reset token from the CLI. The admin API also issues one: `POST /api/v1/users/{id}/password-reset` (`identity.user.manage`) ends the user's sessions. `POST /api/v1/users` returns a one-time reset token on creation (201, `Cache-Control: no-store`). The statement "No HTTP endpoint issues a reset token" no longer holds.
- **Roles.** `user:role:grant` and `user:role:revoke` are implemented, with `role:list`, `role:permission:add` and `role:permission:remove`. The API roles are `PUT /api/v1/users/{id}/roles` and `GET /api/v1/roles`.
- **Re-enable.** A disabled user can be enabled again with `PATCH /api/v1/users/{id}` and `status` `active` (`identity.user.manage`). No CLI command does it.
- **Audit.** Sessions, tokens, MFA, password, user and role events are audited, as listed in ADR-026 implementation notes.
- **Still open.** Key rotation for `app.secret_key`; email-based reset (M3); WebAuthn.
