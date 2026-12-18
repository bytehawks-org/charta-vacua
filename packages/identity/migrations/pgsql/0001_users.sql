-- ADR-025 section 2: users and password reset tokens of charta/identity (prefix cv_identity_).
-- Forward only (ADR-023). Foreign keys stay inside the owner (ADR-012).
-- Personal data: username, email, display_name, last_login_at.

CREATE TABLE cv_identity_user (
    id                  uuid        PRIMARY KEY,
    username            text        NOT NULL,
    email               text        NULL,
    display_name        text        NOT NULL,
    status              text        NOT NULL DEFAULT 'active',
    -- NULL: the user has no usable password yet (for example created by the CLI without one).
    password_hash       text        NULL,
    password_changed_at timestamptz NULL,
    created_at          timestamptz NOT NULL DEFAULT now(),
    updated_at          timestamptz NOT NULL DEFAULT now(),
    last_login_at       timestamptz NULL,
    CONSTRAINT cv_identity_user_username_unique UNIQUE (username),
    CONSTRAINT cv_identity_user_username_format CHECK (username ~ '^[a-z0-9._-]{3,64}$'),
    -- The application stores the address in lowercase, so a plain unique constraint is case-insensitive.
    CONSTRAINT cv_identity_user_email_unique UNIQUE (email),
    CONSTRAINT cv_identity_user_email_lowercase CHECK (email IS NULL OR (email = lower(email) AND email <> '' AND octet_length(email) <= 254)),
    CONSTRAINT cv_identity_user_display_name_length CHECK (char_length(display_name) BETWEEN 1 AND 200),
    CONSTRAINT cv_identity_user_status_valid CHECK (status IN ('active', 'disabled')),
    CONSTRAINT cv_identity_user_password_pair CHECK ((password_hash IS NULL) = (password_changed_at IS NULL))
);

CREATE TABLE cv_identity_password_reset (
    id             uuid        PRIMARY KEY,
    user_id        uuid        NOT NULL REFERENCES cv_identity_user (id) ON DELETE CASCADE,
    -- SHA-256 of the raw token (32 bytes). The raw token is never stored.
    token_hash     bytea       NOT NULL,
    created_at     timestamptz NOT NULL DEFAULT now(),
    expires_at     timestamptz NOT NULL,
    used_at        timestamptz NULL,
    issued_by_kind text        NOT NULL,
    issued_by      uuid        NULL,
    CONSTRAINT cv_identity_password_reset_token_hash_unique UNIQUE (token_hash),
    CONSTRAINT cv_identity_password_reset_token_hash_length CHECK (octet_length(token_hash) = 32),
    CONSTRAINT cv_identity_password_reset_expiry CHECK (expires_at > created_at),
    CONSTRAINT cv_identity_password_reset_issuer_kind CHECK (issued_by_kind IN ('cli', 'user')),
    CONSTRAINT cv_identity_password_reset_issuer_pair CHECK ((issued_by_kind = 'user') = (issued_by IS NOT NULL))
);

CREATE INDEX cv_identity_password_reset_user_idx ON cv_identity_password_reset (user_id);
