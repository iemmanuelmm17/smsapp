-- Phase 2 foundation only: shadow existing provider links without enabling shared access.
-- The existing user_ns_links unique constraint and all owner-scoped access remain intact.
CREATE TABLE provider_identities (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ns_user TEXT NOT NULL,
    ns_domain TEXT NOT NULL,
    created_at TEXT NOT NULL,
    UNIQUE (ns_user, ns_domain)
);

CREATE TABLE provider_identity_memberships (
    user_id INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
    identity_id INTEGER NOT NULL REFERENCES provider_identities(id) ON DELETE RESTRICT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX idx_provider_identity_memberships_identity ON provider_identity_memberships(identity_id, user_id);

-- Existing links are unique, so each initial member maps to its original identity.
INSERT INTO provider_identities (ns_user, ns_domain, created_at)
SELECT ns_user, ns_domain, MIN(created_at) FROM user_ns_links GROUP BY ns_user, ns_domain;
INSERT INTO provider_identity_memberships (user_id, identity_id, created_at, updated_at)
SELECT l.user_id, i.id, l.created_at, l.updated_at
FROM user_ns_links l JOIN provider_identities i ON i.ns_user = l.ns_user AND i.ns_domain = l.ns_domain;

-- Mirror the still-authoritative legacy links until shared inbox authorization is ready.
-- Keep identities after unlink so stable IDs cannot be recycled for another identity.
CREATE TRIGGER provider_identity_link_insert AFTER INSERT ON user_ns_links BEGIN
    INSERT OR IGNORE INTO provider_identities (ns_user, ns_domain, created_at)
        VALUES (NEW.ns_user, NEW.ns_domain, NEW.created_at);
    INSERT INTO provider_identity_memberships (user_id, identity_id, created_at, updated_at)
        SELECT NEW.user_id, id, NEW.created_at, NEW.updated_at FROM provider_identities
        WHERE ns_user = NEW.ns_user AND ns_domain = NEW.ns_domain;
END;

CREATE TRIGGER provider_identity_link_update AFTER UPDATE OF user_id, ns_user, ns_domain, timezone, updated_at ON user_ns_links BEGIN
    INSERT OR IGNORE INTO provider_identities (ns_user, ns_domain, created_at)
        VALUES (NEW.ns_user, NEW.ns_domain, NEW.created_at);
    UPDATE provider_identity_memberships
        SET user_id = NEW.user_id,
            identity_id = (SELECT id FROM provider_identities WHERE ns_user = NEW.ns_user AND ns_domain = NEW.ns_domain),
            updated_at = NEW.updated_at
        WHERE user_id = OLD.user_id;
END;

CREATE TRIGGER provider_identity_link_delete AFTER DELETE ON user_ns_links BEGIN
    DELETE FROM provider_identity_memberships WHERE user_id = OLD.user_id;
END;
