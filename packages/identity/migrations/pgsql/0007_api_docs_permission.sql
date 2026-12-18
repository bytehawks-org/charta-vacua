-- ADR-010 revision 2, ADR-026 section 2: the built-in `admin` role holds `core.api_docs.read` (the OpenAPI document and Swagger UI).
-- Maintainer decision 2026-12-18, part of the M2 baseline. Later modules do not grant their permissions automatically (ADR-026).
-- Forward only (ADR-023). The statement is idempotent. No other built-in role gets the permission (deny by default).

INSERT INTO cv_identity_role_permission (role_key, permission) VALUES
    ('admin', 'core.api_docs.read')
ON CONFLICT DO NOTHING;
