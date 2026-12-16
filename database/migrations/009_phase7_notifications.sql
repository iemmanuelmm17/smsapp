-- Phase 7 opt-in email notification queue and bounded delivery state.
CREATE TABLE IF NOT EXISTS notification_preferences (
    owner_user_id INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
    email_enabled INTEGER NOT NULL DEFAULT 0 CHECK (email_enabled IN (0, 1)),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS smtp_notifications (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    message_id INTEGER NOT NULL REFERENCES messages(id) ON DELETE CASCADE,
    status TEXT NOT NULL DEFAULT 'queued' CHECK (status IN ('queued', 'claimed', 'sent', 'failed', 'uncertain', 'cancelled')),
    attempts INTEGER NOT NULL DEFAULT 0 CHECK (attempts >= 0),
    retry_count INTEGER NOT NULL DEFAULT 0 CHECK (retry_count >= 0),
    next_attempt_at TEXT NOT NULL,
    claimed_at TEXT,
    claim_token TEXT,
    sent_at TEXT,
    last_error_code TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (owner_user_id, message_id)
);

CREATE INDEX IF NOT EXISTS idx_smtp_notifications_claim
    ON smtp_notifications(status, next_attempt_at, id);
CREATE INDEX IF NOT EXISTS idx_smtp_notifications_owner
    ON smtp_notifications(owner_user_id, id DESC);

CREATE TRIGGER IF NOT EXISTS smtp_notifications_message_owner_insert
BEFORE INSERT ON smtp_notifications
WHEN NOT EXISTS (
    SELECT 1 FROM messages m
    WHERE m.id = NEW.message_id AND m.owner_user_id = NEW.owner_user_id
      AND m.direction = 'inbound' AND m.deleted_at IS NULL
)
BEGIN
    SELECT RAISE(ABORT, 'smtp_notification_message_owner_mismatch');
END;

CREATE TRIGGER IF NOT EXISTS smtp_notifications_message_owner_update
BEFORE UPDATE OF owner_user_id, message_id ON smtp_notifications
WHEN NOT EXISTS (
    SELECT 1 FROM messages m
    WHERE m.id = NEW.message_id AND m.owner_user_id = NEW.owner_user_id
      AND m.direction = 'inbound' AND m.deleted_at IS NULL
)
BEGIN
    SELECT RAISE(ABORT, 'smtp_notification_message_owner_mismatch');
END;
