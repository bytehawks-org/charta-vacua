-- ADR-026 sections 1 and 2, ADR-027 section 3: roles, role permissions and user roles of charta/identity.
-- Forward only (ADR-023). Foreign keys stay inside the owner (ADR-012).
-- A permission string in cv_identity_role_permission has no foreign key: permissions are declared by modules at
-- run time (registry auth.permissions), and a permission that no active module declares is never granted (deny by default).

CREATE TABLE cv_identity_role (
    key        text        PRIMARY KEY,
    label_key  text        NOT NULL,
    builtin    boolean     NOT NULL DEFAULT false,
    created_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT cv_identity_role_key_format CHECK (key ~ '^[a-z][a-z0-9_]{1,63}$'),
    CONSTRAINT cv_identity_role_label_not_empty CHECK (char_length(label_key) > 0)
);

CREATE TABLE cv_identity_role_permission (
    role_key   text NOT NULL REFERENCES cv_identity_role (key) ON DELETE CASCADE,
    permission text NOT NULL,
    PRIMARY KEY (role_key, permission),
    CONSTRAINT cv_identity_role_permission_format CHECK (permission ~ '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$')
);

CREATE TABLE cv_identity_user_role (
    user_id    uuid        NOT NULL REFERENCES cv_identity_user (id) ON DELETE CASCADE,
    role_key   text        NOT NULL REFERENCES cv_identity_role (key),
    granted_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (user_id, role_key)
);

CREATE INDEX cv_identity_user_role_role_idx ON cv_identity_user_role (role_key);

-- Built-in roles cannot be deleted (ADR-026 section 2). The trigger is a PostgreSQL construct that carries this invariant;
-- a future engine adapter must provide an equivalent guard (portability note, GR-001).
CREATE FUNCTION cv_identity_role_protect_builtin() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF OLD.builtin THEN
        RAISE EXCEPTION 'A built-in role cannot be deleted' USING ERRCODE = '23001';
    END IF;
    RETURN OLD;
END;
$$;

CREATE TRIGGER cv_identity_role_protect_builtin_trg
    BEFORE DELETE ON cv_identity_role
    FOR EACH ROW EXECUTE FUNCTION cv_identity_role_protect_builtin();

INSERT INTO cv_identity_role (key, label_key, builtin) VALUES
    ('reader', 'identity.role.label.reader', true),
    ('author', 'identity.role.label.author', true),
    ('editor', 'identity.role.label.editor', true),
    ('admin',  'identity.role.label.admin',  true);

-- reader
INSERT INTO cv_identity_role_permission (role_key, permission) VALUES
    ('reader', 'content.item.read');
-- author = reader + own drafts
INSERT INTO cv_identity_role_permission (role_key, permission) VALUES
    ('author', 'content.item.read'),
    ('author', 'content.item.create'),
    ('author', 'content.item.update_own'),
    ('author', 'content.draft.read_own'),
    ('author', 'content.item.delete_own');
-- editor = author + any item + publishing
INSERT INTO cv_identity_role_permission (role_key, permission) VALUES
    ('editor', 'content.item.read'),
    ('editor', 'content.item.create'),
    ('editor', 'content.item.update_own'),
    ('editor', 'content.draft.read_own'),
    ('editor', 'content.item.delete_own'),
    ('editor', 'content.item.update'),
    ('editor', 'content.draft.read'),
    ('editor', 'content.item.delete'),
    ('editor', 'content.item.publish');
-- admin = editor + identity administration
INSERT INTO cv_identity_role_permission (role_key, permission) VALUES
    ('admin', 'content.item.read'),
    ('admin', 'content.item.create'),
    ('admin', 'content.item.update_own'),
    ('admin', 'content.draft.read_own'),
    ('admin', 'content.item.delete_own'),
    ('admin', 'content.item.update'),
    ('admin', 'content.draft.read'),
    ('admin', 'content.item.delete'),
    ('admin', 'content.item.publish'),
    ('admin', 'identity.user.read'),
    ('admin', 'identity.user.manage'),
    ('admin', 'identity.role.manage'),
    ('admin', 'identity.token.manage'),
    ('admin', 'identity.audit.read');
