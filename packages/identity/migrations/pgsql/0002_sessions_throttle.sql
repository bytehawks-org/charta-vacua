-- ADR-025 sections 3 and 4: server-side sessions and login throttling of charta/identity.
-- Forward only (ADR-023). Foreign keys stay inside the owner (ADR-012).
-- Secrets: only the SHA-256 of a session token and HMAC keys are stored, never the raw token or a username in clear.

CREATE TABLE cv_identity_session (
    id                  uuid        PRIMARY KEY,
    -- SHA-256 of the raw session token (32 bytes). The raw token lives in the cookie only.
    token_hash          bytea       NOT NULL,
    user_id             uuid        NOT NULL REFERENCES cv_identity_user (id) ON DELETE CASCADE,
    -- 32 random bytes; compared with hash_equals against the X-CSRF-Token header.
    csrf_token          bytea       NOT NULL,
    state               text        NOT NULL DEFAULT 'active',
    created_at          timestamptz NOT NULL DEFAULT now(),
    last_seen_at        timestamptz NOT NULL DEFAULT now(),
    -- Time of the last password or MFA proof (used for "recent authentication" checks).
    authenticated_at    timestamptz NOT NULL DEFAULT now(),
    idle_expires_at     timestamptz NOT NULL,
    absolute_expires_at timestamptz NOT NULL,
    CONSTRAINT cv_identity_session_token_hash_unique UNIQUE (token_hash),
    CONSTRAINT cv_identity_session_token_hash_length CHECK (octet_length(token_hash) = 32),
    CONSTRAINT cv_identity_session_csrf_length CHECK (octet_length(csrf_token) = 32),
    CONSTRAINT cv_identity_session_state_valid CHECK (state IN ('active', 'mfa_pending')),
    CONSTRAINT cv_identity_session_expiry CHECK (absolute_expires_at > created_at AND idle_expires_at > created_at)
);

CREATE INDEX cv_identity_session_user_idx ON cv_identity_session (user_id);
CREATE INDEX cv_identity_session_expiry_idx ON cv_identity_session (absolute_expires_at);

CREATE TABLE cv_identity_throttle (
    scope        text        NOT NULL,
    -- HMAC-SHA-256 (subkey of app.secret_key) of the normalized key: an unknown username is never stored in clear.
    key_hash     bytea       NOT NULL,
    window_start timestamptz NOT NULL,
    failures     integer     NOT NULL,
    PRIMARY KEY (scope, key_hash),
    CONSTRAINT cv_identity_throttle_scope_valid CHECK (scope IN ('account', 'address', 'reset', 'mfa')),
    CONSTRAINT cv_identity_throttle_key_hash_length CHECK (octet_length(key_hash) = 32),
    CONSTRAINT cv_identity_throttle_failures_positive CHECK (failures >= 1)
);

CREATE INDEX cv_identity_throttle_window_idx ON cv_identity_throttle (window_start);
