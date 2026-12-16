-- Phase 6 contacts: preserve provider fields and enforce tenant-safe sharing/group membership.
ALTER TABLE contacts_cache ADD COLUMN provider_data_json TEXT NOT NULL DEFAULT '{}';

CREATE INDEX IF NOT EXISTS idx_contacts_scope_domain_owner
    ON contacts_cache(scope, ns_domain, owner_user_id);
CREATE INDEX IF NOT EXISTS idx_contact_shares_recipient
    ON contact_shares(shared_with_user_id, contact_id);
CREATE INDEX IF NOT EXISTS idx_contact_group_members_contact
    ON contact_group_members(contact_id, group_id);

CREATE TRIGGER IF NOT EXISTS contacts_cache_scope_tenant_insert
BEFORE INSERT ON contacts_cache
WHEN (NEW.scope = 'personal' AND (
        NEW.owner_user_id IS NULL OR NEW.ns_domain = '' OR NEW.ns_contact_id = ''
        OR NOT EXISTS (SELECT 1 FROM user_ns_links WHERE user_id = NEW.owner_user_id AND ns_domain = NEW.ns_domain)
      ))
  OR (NEW.scope = 'shared' AND (
        NEW.owner_user_id IS NOT NULL OR NEW.ns_domain = '' OR NEW.ns_contact_id = ''
        OR NOT EXISTS (SELECT 1 FROM user_ns_links WHERE ns_domain = NEW.ns_domain)
      ))
  OR (NEW.scope = 'app_shared' AND (
        NEW.owner_user_id IS NULL
        OR (NEW.ns_domain <> '' AND NOT EXISTS (
            SELECT 1 FROM user_ns_links WHERE user_id = NEW.owner_user_id AND ns_domain = NEW.ns_domain
        ))
      ))
BEGIN
    SELECT RAISE(ABORT, 'contact_scope_tenant_mismatch');
END;

CREATE TRIGGER IF NOT EXISTS contacts_cache_scope_tenant_update
BEFORE UPDATE OF owner_user_id, scope, ns_domain, ns_contact_id ON contacts_cache
WHEN (NEW.scope = 'personal' AND (
        NEW.owner_user_id IS NULL OR NEW.ns_domain = '' OR NEW.ns_contact_id = ''
        OR NOT EXISTS (SELECT 1 FROM user_ns_links WHERE user_id = NEW.owner_user_id AND ns_domain = NEW.ns_domain)
      ))
  OR (NEW.scope = 'shared' AND (
        NEW.owner_user_id IS NOT NULL OR NEW.ns_domain = '' OR NEW.ns_contact_id = ''
        OR NOT EXISTS (SELECT 1 FROM user_ns_links WHERE ns_domain = NEW.ns_domain)
      ))
  OR (NEW.scope = 'app_shared' AND (
        NEW.owner_user_id IS NULL
        OR (NEW.ns_domain <> '' AND NOT EXISTS (
            SELECT 1 FROM user_ns_links WHERE user_id = NEW.owner_user_id AND ns_domain = NEW.ns_domain
        ))
      ))
BEGIN
    SELECT RAISE(ABORT, 'contact_scope_tenant_mismatch');
END;

CREATE TRIGGER IF NOT EXISTS contact_shares_same_tenant_insert
BEFORE INSERT ON contact_shares
WHEN NOT EXISTS (
    SELECT 1
    FROM contacts_cache c
    JOIN user_ns_links owner_link ON owner_link.user_id = c.owner_user_id
    JOIN user_ns_links recipient_link ON recipient_link.user_id = NEW.shared_with_user_id
    JOIN users recipient ON recipient.id = NEW.shared_with_user_id AND recipient.status = 'active'
    WHERE c.id = NEW.contact_id
      AND c.scope IN ('personal', 'app_shared')
      AND c.owner_user_id <> NEW.shared_with_user_id
      AND c.ns_domain <> ''
      AND owner_link.ns_domain = c.ns_domain
      AND recipient_link.ns_domain = c.ns_domain
)
BEGIN
    SELECT RAISE(ABORT, 'contact_share_tenant_mismatch');
END;

CREATE TRIGGER IF NOT EXISTS contact_shares_same_tenant_update
BEFORE UPDATE OF contact_id, shared_with_user_id ON contact_shares
WHEN NOT EXISTS (
    SELECT 1
    FROM contacts_cache c
    JOIN user_ns_links owner_link ON owner_link.user_id = c.owner_user_id
    JOIN user_ns_links recipient_link ON recipient_link.user_id = NEW.shared_with_user_id
    JOIN users recipient ON recipient.id = NEW.shared_with_user_id AND recipient.status = 'active'
    WHERE c.id = NEW.contact_id
      AND c.scope IN ('personal', 'app_shared')
      AND c.owner_user_id <> NEW.shared_with_user_id
      AND c.ns_domain <> ''
      AND owner_link.ns_domain = c.ns_domain
      AND recipient_link.ns_domain = c.ns_domain
)
BEGIN
    SELECT RAISE(ABORT, 'contact_share_tenant_mismatch');
END;

CREATE TRIGGER IF NOT EXISTS contact_group_member_tenant_insert
BEFORE INSERT ON contact_group_members
WHEN NOT EXISTS (
    SELECT 1
    FROM contact_groups g
    JOIN contacts_cache c ON c.id = NEW.contact_id
    WHERE g.id = NEW.group_id
      AND (
        (c.owner_user_id = g.owner_user_id AND c.scope = 'app_shared')
        OR (c.owner_user_id = g.owner_user_id AND c.scope = 'personal'
          AND c.ns_domain = COALESCE((SELECT ns_domain FROM user_ns_links WHERE user_id = g.owner_user_id), ''))
        OR (c.scope = 'shared' AND c.ns_domain <> ''
          AND c.ns_domain = (SELECT ns_domain FROM user_ns_links WHERE user_id = g.owner_user_id))
        OR EXISTS (
          SELECT 1 FROM contact_shares cs
          WHERE cs.contact_id = c.id AND cs.shared_with_user_id = g.owner_user_id
            AND c.ns_domain <> ''
            AND c.ns_domain = (SELECT ns_domain FROM user_ns_links WHERE user_id = g.owner_user_id)
            AND c.ns_domain = (SELECT ns_domain FROM user_ns_links WHERE user_id = c.owner_user_id)
        )
      )
)
BEGIN
    SELECT RAISE(ABORT, 'contact_group_member_tenant_mismatch');
END;

CREATE TRIGGER IF NOT EXISTS contact_group_member_tenant_update
BEFORE UPDATE OF group_id, contact_id ON contact_group_members
WHEN NOT EXISTS (
    SELECT 1
    FROM contact_groups g
    JOIN contacts_cache c ON c.id = NEW.contact_id
    WHERE g.id = NEW.group_id
      AND (
        (c.owner_user_id = g.owner_user_id AND c.scope = 'app_shared')
        OR (c.owner_user_id = g.owner_user_id AND c.scope = 'personal'
          AND c.ns_domain = COALESCE((SELECT ns_domain FROM user_ns_links WHERE user_id = g.owner_user_id), ''))
        OR (c.scope = 'shared' AND c.ns_domain <> ''
          AND c.ns_domain = (SELECT ns_domain FROM user_ns_links WHERE user_id = g.owner_user_id))
        OR EXISTS (
          SELECT 1 FROM contact_shares cs
          WHERE cs.contact_id = c.id AND cs.shared_with_user_id = g.owner_user_id
            AND c.ns_domain <> ''
            AND c.ns_domain = (SELECT ns_domain FROM user_ns_links WHERE user_id = g.owner_user_id)
            AND c.ns_domain = (SELECT ns_domain FROM user_ns_links WHERE user_id = c.owner_user_id)
        )
      )
)
BEGIN
    SELECT RAISE(ABORT, 'contact_group_member_tenant_mismatch');
END;
