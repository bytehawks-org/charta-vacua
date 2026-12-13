-- ADR-024 section 2: content tables of charta/content (prefix cv_content_).
-- Forward only (ADR-023). Foreign keys stay inside the owner (ADR-012).
-- Revisions are immutable by application rule; there is no trigger in M1.

CREATE TABLE cv_content_translation_group (
    id         uuid        PRIMARY KEY,
    created_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE cv_content_item (
    id                    uuid        PRIMARY KEY,
    translation_group_id  uuid        NOT NULL REFERENCES cv_content_translation_group (id),
    type                  text        NOT NULL,
    locale                text        NOT NULL,
    slug                  text        NOT NULL,
    -- Both revision pointers are plain uuid columns: item and revision reference
    -- each other, and the application keeps the pointers (ADR-024 section 2).
    current_revision_id   uuid        NULL,
    published_revision_id uuid        NULL,
    lock_version          bigint      NOT NULL DEFAULT 0,
    created_at            timestamptz NOT NULL DEFAULT now(),
    updated_at            timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT cv_content_item_type_not_empty CHECK (type <> ''),
    CONSTRAINT cv_content_item_locale_not_empty CHECK (locale <> ''),
    CONSTRAINT cv_content_item_slug_not_empty CHECK (slug <> ''),
    CONSTRAINT cv_content_item_slug_max_bytes CHECK (octet_length(slug) <= 200),
    CONSTRAINT cv_content_item_lock_version_non_negative CHECK (lock_version >= 0),
    CONSTRAINT cv_content_item_group_locale_unique UNIQUE (translation_group_id, locale),
    CONSTRAINT cv_content_item_type_locale_slug_unique UNIQUE (type, locale, slug)
);

CREATE TABLE cv_content_revision (
    id            uuid        PRIMARY KEY,
    item_id       uuid        NOT NULL REFERENCES cv_content_item (id) ON DELETE CASCADE,
    number        integer     NOT NULL,
    title         text        NOT NULL,
    fields        jsonb       NOT NULL,
    document      jsonb       NOT NULL,
    document_hash text        NOT NULL,
    created_at    timestamptz NOT NULL DEFAULT now(),
    author_id     uuid        NULL,
    CONSTRAINT cv_content_revision_number_positive CHECK (number >= 1),
    CONSTRAINT cv_content_revision_title_not_empty CHECK (title <> ''),
    CONSTRAINT cv_content_revision_item_number_unique UNIQUE (item_id, number)
);

-- The API lists items ordered by id (UUIDv7, time-ordered) with the filters
-- type, locale and translation group, and pages by id (ADR-024 section 6).
-- translation_group_id is the leading column of the unique constraint above,
-- but that index cannot serve "order by id" within a group.
CREATE INDEX cv_content_item_type_id_idx ON cv_content_item (type, id);
CREATE INDEX cv_content_item_locale_id_idx ON cv_content_item (locale, id);
CREATE INDEX cv_content_item_group_id_idx ON cv_content_item (translation_group_id, id);
