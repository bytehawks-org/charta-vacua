-- ADR-026 section 4: the audit table of charta/identity, with the common audit schema of all owners.
-- Forward only (ADR-023). Append-only by contract: the application has no UPDATE or DELETE path (retention: ADR-018).
-- No foreign key on actor_id or resource_id: an audit row must outlive the user or resource it names (ADR-012).
-- Portability note: uuid, timestamptz and jsonb are PostgreSQL types; MySQL/MariaDB would use CHAR(36), DATETIME(6) and JSON.

CREATE TABLE cv_identity_audit (
    id             uuid        PRIMARY KEY,
    occurred_at    timestamptz NOT NULL,
    -- NULL for the operator (cli) and the system.
    actor_id       uuid,
    actor_kind     text        NOT NULL,
    -- A permission or an event name.
    action         text        NOT NULL,
    resource_type  text,
    resource_id    text,
    outcome        text        NOT NULL,
    correlation_id text,
    details        jsonb       NOT NULL DEFAULT '{}',
    CONSTRAINT cv_identity_audit_actor_kind CHECK (actor_kind IN ('user', 'token', 'cli', 'system')),
    CONSTRAINT cv_identity_audit_outcome CHECK (outcome IN ('success', 'denied', 'failure')),
    CONSTRAINT cv_identity_audit_details_object CHECK (jsonb_typeof(details) = 'object')
);

CREATE INDEX cv_identity_audit_order_idx ON cv_identity_audit (occurred_at DESC, id DESC);
