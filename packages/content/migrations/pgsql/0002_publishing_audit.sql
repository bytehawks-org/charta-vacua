-- ADR-027 sections 1 and 2: publishing columns of cv_content_item and the audit table of charta/content (ADR-026 section 4).
-- Forward only (ADR-023); additive: no column is dropped or rewritten, the M1 rows keep their meaning (never published).
-- Portability note: uuid, timestamptz and jsonb are PostgreSQL types; MySQL/MariaDB would use CHAR(36), DATETIME(6) and JSON.

ALTER TABLE cv_content_item
    ADD COLUMN published_at       timestamptz NULL,
    -- User UUID of the publisher; NULL for the operator (CLI). No foreign key: the user belongs to charta/identity (ADR-012).
    ADD COLUMN published_by       uuid        NULL,
    -- Set on the first publish and never cleared: "never published" stays decidable after an unpublish (delete_own rule).
    ADD COLUMN first_published_at timestamptz NULL;

-- published_at is set exactly when a revision is published; a once-published item has first_published_at.
ALTER TABLE cv_content_item
    ADD CONSTRAINT cv_content_item_published_pair CHECK ((published_revision_id IS NULL) = (published_at IS NULL)),
    ADD CONSTRAINT cv_content_item_published_by_needs_publication CHECK (published_by IS NULL OR published_revision_id IS NOT NULL),
    ADD CONSTRAINT cv_content_item_first_published CHECK (published_revision_id IS NULL OR first_published_at IS NOT NULL);

-- The published revision must belong to the same item. Item and revision stay without a circular constraint on the
-- current pointer (ADR-024 section 2); this composite key covers the published pointer only. A NULL pointer is not checked.
ALTER TABLE cv_content_revision
    ADD CONSTRAINT cv_content_revision_id_item_unique UNIQUE (id, item_id);
ALTER TABLE cv_content_item
    ADD CONSTRAINT cv_content_item_published_revision_fk FOREIGN KEY (published_revision_id, id)
        REFERENCES cv_content_revision (id, item_id);

CREATE TABLE cv_content_audit (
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
    CONSTRAINT cv_content_audit_actor_kind CHECK (actor_kind IN ('user', 'token', 'cli', 'system')),
    CONSTRAINT cv_content_audit_outcome CHECK (outcome IN ('success', 'denied', 'failure')),
    CONSTRAINT cv_content_audit_details_object CHECK (jsonb_typeof(details) = 'object')
);

-- No foreign key on actor_id or resource_id: an audit row must outlive the item or user it names (ADR-012).
CREATE INDEX cv_content_audit_order_idx ON cv_content_audit (occurred_at DESC, id DESC);
