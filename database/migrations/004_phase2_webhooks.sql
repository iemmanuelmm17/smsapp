-- Phase 2 webhook ownership, callback secrets, verification metadata, and queue recovery.
ALTER TABLE ns_subscriptions ADD COLUMN owner_user_id INTEGER REFERENCES users(id) ON DELETE CASCADE;
ALTER TABLE ns_subscriptions ADD COLUMN callback_secret_hash TEXT;
ALTER TABLE ns_subscriptions ADD COLUMN callback_secret_ciphertext BLOB;
ALTER TABLE ns_subscriptions ADD COLUMN callback_url_ciphertext BLOB;
ALTER TABLE ns_subscriptions ADD COLUMN subscription_reseller TEXT NOT NULL DEFAULT '';
ALTER TABLE ns_subscriptions ADD COLUMN remote_status TEXT NOT NULL DEFAULT '';
ALTER TABLE ns_subscriptions ADD COLUMN remote_error_count INTEGER NOT NULL DEFAULT 0 CHECK (remote_error_count >= 0);
ALTER TABLE ns_subscriptions ADD COLUMN remote_posts_count INTEGER NOT NULL DEFAULT 0 CHECK (remote_posts_count >= 0);
ALTER TABLE ns_subscriptions ADD COLUMN current_active_server TEXT;
ALTER TABLE ns_subscriptions ADD COLUMN last_reconciled_at TEXT;

ALTER TABLE webhook_events ADD COLUMN owner_user_id INTEGER REFERENCES users(id) ON DELETE CASCADE;
ALTER TABLE webhook_events ADD COLUMN subscription_row_id INTEGER REFERENCES ns_subscriptions(id) ON DELETE SET NULL;
ALTER TABLE webhook_events ADD COLUMN processing_at TEXT;

ALTER TABLE sessions_cache ADD COLUMN remote_deleted_at TEXT;
ALTER TABLE messages ADD COLUMN status_updated_at TEXT;

CREATE UNIQUE INDEX IF NOT EXISTS idx_ns_subscriptions_owner_model
    ON ns_subscriptions(owner_user_id, model) WHERE owner_user_id IS NOT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS idx_ns_subscriptions_callback_secret
    ON ns_subscriptions(callback_secret_hash) WHERE callback_secret_hash IS NOT NULL;
CREATE INDEX IF NOT EXISTS idx_webhook_owner_status
    ON webhook_events(owner_user_id, status, received_at);
