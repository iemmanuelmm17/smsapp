-- Allow the internal membership table to represent many-to-many identities.
-- Legacy links remain authoritative and still prevent shared identities/users;
-- no additional memberships are exposed or supported by the application yet.
DROP TRIGGER provider_identity_link_insert;
DROP TRIGGER provider_identity_link_update;
DROP TRIGGER provider_identity_link_delete;

CREATE TABLE provider_identity_memberships_new (
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    identity_id INTEGER NOT NULL REFERENCES provider_identities(id) ON DELETE RESTRICT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    PRIMARY KEY (user_id, identity_id)
);
INSERT INTO provider_identity_memberships_new (user_id, identity_id, created_at, updated_at)
SELECT user_id, identity_id, created_at, updated_at FROM provider_identity_memberships;
DROP TABLE provider_identity_memberships;
ALTER TABLE provider_identity_memberships_new RENAME TO provider_identity_memberships;
CREATE INDEX idx_provider_identity_memberships_identity ON provider_identity_memberships(identity_id, user_id);

-- Mirror only the legacy identity, never all memberships for a user.
CREATE TRIGGER provider_identity_link_insert AFTER INSERT ON user_ns_links BEGIN
    INSERT OR IGNORE INTO provider_identities (ns_user, ns_domain, created_at)
        VALUES (NEW.ns_user, NEW.ns_domain, NEW.created_at);
    INSERT OR IGNORE INTO provider_identity_memberships (user_id, identity_id, created_at, updated_at)
        SELECT NEW.user_id, id, NEW.created_at, NEW.updated_at FROM provider_identities
        WHERE ns_user = NEW.ns_user AND ns_domain = NEW.ns_domain;
END;

CREATE TRIGGER provider_identity_link_update AFTER UPDATE OF user_id, ns_user, ns_domain, timezone, updated_at ON user_ns_links BEGIN
    INSERT OR IGNORE INTO provider_identities (ns_user, ns_domain, created_at)
        VALUES (NEW.ns_user, NEW.ns_domain, NEW.created_at);
    DELETE FROM provider_identity_memberships WHERE user_id = OLD.user_id
        AND identity_id = (SELECT id FROM provider_identities WHERE ns_user = OLD.ns_user AND ns_domain = OLD.ns_domain)
        AND (OLD.user_id <> NEW.user_id OR OLD.ns_user <> NEW.ns_user OR OLD.ns_domain <> NEW.ns_domain);
    INSERT OR IGNORE INTO provider_identity_memberships (user_id, identity_id, created_at, updated_at)
        SELECT NEW.user_id, id, NEW.created_at, NEW.updated_at FROM provider_identities
        WHERE ns_user = NEW.ns_user AND ns_domain = NEW.ns_domain;
    UPDATE provider_identity_memberships SET updated_at = NEW.updated_at
        WHERE user_id = NEW.user_id AND identity_id =
            (SELECT id FROM provider_identities WHERE ns_user = NEW.ns_user AND ns_domain = NEW.ns_domain);
END;

CREATE TRIGGER provider_identity_link_delete AFTER DELETE ON user_ns_links BEGIN
    DELETE FROM provider_identity_memberships WHERE user_id = OLD.user_id
        AND identity_id = (SELECT id FROM provider_identities WHERE ns_user = OLD.ns_user AND ns_domain = OLD.ns_domain);
END;
