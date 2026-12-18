-- Inert migration snapshots only: SMTP workers never read this table. These
-- records must not be used as a delivery queue or imply authorization.
CREATE TABLE shared_notification_archive (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    legacy_notification_id INTEGER NOT NULL UNIQUE,
    recipient_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    shared_message_id INTEGER NOT NULL REFERENCES shared_messages(id) ON DELETE CASCADE,
    status TEXT NOT NULL CHECK (status IN ('queued', 'claimed', 'sent', 'failed', 'uncertain', 'cancelled')),
    attempts INTEGER NOT NULL CHECK (attempts >= 0),
    retry_count INTEGER NOT NULL CHECK (retry_count >= 0),
    next_attempt_at TEXT NOT NULL,
    claimed_at TEXT,
    claim_token TEXT,
    sent_at TEXT,
    last_error_code TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (recipient_user_id, shared_message_id)
);
