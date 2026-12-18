-- ADR-025 section 6: TOTP multi-factor authentication of charta/identity.
-- Forward only (ADR-023). Foreign keys stay inside the owner (ADR-012).
-- Secrets: the TOTP secret is stored only as a libsodium secretbox ciphertext; recovery codes only as password hashes.

CREATE TABLE cv_identity_mfa_totp (
    user_id           uuid        PRIMARY KEY REFERENCES cv_identity_user (id) ON DELETE CASCADE,
    -- 24-byte nonce followed by the crypto_secretbox ciphertext (32-byte base32 secret + 16-byte tag) = 72 bytes.
    secret_ciphertext bytea       NOT NULL,
    -- Identifier of the application key generation that encrypted the secret (1 until a key rotation exists).
    key_id            smallint    NOT NULL DEFAULT 1,
    -- NULL while the enrolment waits for its first valid code.
    confirmed_at      timestamptz,
    -- Time step (unix time / 30) of the last accepted code; a code is accepted only for a greater step (replay protection).
    last_used_step    bigint,
    created_at        timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT cv_identity_mfa_totp_ciphertext_length CHECK (octet_length(secret_ciphertext) = 72),
    CONSTRAINT cv_identity_mfa_totp_key_id_positive CHECK (key_id >= 1),
    CONSTRAINT cv_identity_mfa_totp_step_positive CHECK (last_used_step IS NULL OR last_used_step >= 0),
    -- A pending enrolment has not used any code yet.
    CONSTRAINT cv_identity_mfa_totp_pending_unused CHECK (confirmed_at IS NOT NULL OR last_used_step IS NULL)
);

CREATE TABLE cv_identity_recovery_code (
    id         uuid        PRIMARY KEY,
    user_id    uuid        NOT NULL REFERENCES cv_identity_user (id) ON DELETE CASCADE,
    -- password_hash() of the normalized code.
    code_hash  text        NOT NULL,
    used_at    timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT cv_identity_recovery_code_hash_not_empty CHECK (char_length(code_hash) > 0)
);

CREATE INDEX cv_identity_recovery_code_user_idx ON cv_identity_recovery_code (user_id);
