-- ADR-025 section 5: personal access tokens of charta/identity.
-- Forward only (ADR-023). The foreign key stays inside the owner (ADR-012).
-- Secrets: only the SHA-256 of the full token and its first 12 characters (identification) are stored.

CREATE TABLE cv_identity_token (
    id           uuid        PRIMARY KEY,
    user_id      uuid        NOT NULL REFERENCES cv_identity_user (id) ON DELETE CASCADE,
    name         text        NOT NULL,
    -- First 12 characters of the full token ("cvpat_" + 6), in clear; not unique.
    prefix       text        NOT NULL,
    -- SHA-256 of the full token string (32 bytes).
    token_hash   bytea       NOT NULL,
    -- List of permission strings; NULL means every permission of the user. The intersection is enforced by the authorizer.
    permissions  jsonb,
    created_at   timestamptz NOT NULL DEFAULT now(),
    expires_at   timestamptz NOT NULL,
    last_used_at timestamptz,
    revoked_at   timestamptz,
    CONSTRAINT cv_identity_token_hash_unique UNIQUE (token_hash),
    CONSTRAINT cv_identity_token_hash_length CHECK (octet_length(token_hash) = 32),
    CONSTRAINT cv_identity_token_name_length CHECK (char_length(name) BETWEEN 1 AND 100),
    CONSTRAINT cv_identity_token_prefix_format CHECK (prefix ~ '^cvpat_[A-Za-z0-9_-]{6}$'),
    CONSTRAINT cv_identity_token_permissions_array CHECK (permissions IS NULL OR jsonb_typeof(permissions) = 'array'),
    CONSTRAINT cv_identity_token_expiry CHECK (expires_at > created_at)
);

CREATE INDEX cv_identity_token_user_idx ON cv_identity_token (user_id);
