-- Dormant history must never silently follow a number transfer or identity rename.
-- Refuse an upgrade if previously populated shared rows already disagree.
CREATE TEMP TABLE shared_history_ownership_migration_check (invalid INTEGER NOT NULL CHECK (invalid = 0));
INSERT INTO shared_history_ownership_migration_check (invalid)
SELECT 1 WHERE EXISTS (
    SELECT 1 FROM shared_conversations c
    LEFT JOIN provider_identities i ON i.id = c.identity_id
    LEFT JOIN sms_numbers n ON n.id = c.sms_number_id
    WHERE i.id IS NULL OR n.id IS NULL OR c.ns_domain <> i.ns_domain
       OR n.ns_domain <> i.ns_domain OR n.owner_ns_user <> i.ns_user
);
DROP TABLE shared_history_ownership_migration_check;

CREATE TRIGGER shared_history_number_ownership_update
BEFORE UPDATE OF ns_number, owner_ns_user, ns_domain ON sms_numbers
WHEN (NEW.ns_number IS NOT OLD.ns_number OR NEW.owner_ns_user IS NOT OLD.owner_ns_user OR NEW.ns_domain IS NOT OLD.ns_domain)
 AND EXISTS (SELECT 1 FROM shared_conversations c WHERE c.sms_number_id = OLD.id)
BEGIN SELECT RAISE(ABORT, 'shared_history_number_change_requires_migration'); END;

CREATE TRIGGER shared_history_number_delete
BEFORE DELETE ON sms_numbers
WHEN EXISTS (SELECT 1 FROM shared_conversations c WHERE c.sms_number_id = OLD.id)
BEGIN SELECT RAISE(ABORT, 'shared_history_number_delete_requires_migration'); END;

CREATE TRIGGER shared_history_identity_update
BEFORE UPDATE OF ns_user, ns_domain ON provider_identities
WHEN (NEW.ns_user IS NOT OLD.ns_user OR NEW.ns_domain IS NOT OLD.ns_domain)
 AND EXISTS (SELECT 1 FROM shared_conversations c WHERE c.identity_id = OLD.id)
BEGIN SELECT RAISE(ABORT, 'shared_history_identity_change_requires_migration'); END;

CREATE TRIGGER shared_history_identity_delete
BEFORE DELETE ON provider_identities
WHEN EXISTS (SELECT 1 FROM shared_conversations c WHERE c.identity_id = OLD.id)
BEGIN SELECT RAISE(ABORT, 'shared_history_identity_delete_requires_migration'); END;
