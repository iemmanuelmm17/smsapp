-- Phase 5: inbound keyword compliance, scheduled replies, and replay-safe automation.
ALTER TABLE scheduled_messages ADD COLUMN source_message_id INTEGER REFERENCES messages(id) ON DELETE SET NULL;
ALTER TABLE scheduled_messages ADD COLUMN auto_reply_rule_id INTEGER REFERENCES auto_replies(id) ON DELETE SET NULL;
ALTER TABLE scheduled_messages ADD COLUMN compliance_kind TEXT CHECK (compliance_kind IN ('stop', 'start', 'help'));

CREATE UNIQUE INDEX IF NOT EXISTS idx_scheduled_source_message
    ON scheduled_messages(source_message_id) WHERE source_message_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS idx_scheduled_auto_reply_rule
    ON scheduled_messages(auto_reply_rule_id, status, scheduled_at);

CREATE TABLE IF NOT EXISTS auto_reply_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    message_id INTEGER NOT NULL REFERENCES messages(id) ON DELETE CASCADE,
    sms_number TEXT NOT NULL,
    remote_number TEXT NOT NULL,
    event_kind TEXT NOT NULL CHECK (event_kind IN ('stop', 'start', 'help', 'auto_reply', 'no_match')),
    auto_reply_id INTEGER REFERENCES auto_replies(id) ON DELETE SET NULL,
    scheduled_message_id INTEGER REFERENCES scheduled_messages(id) ON DELETE SET NULL,
    status TEXT NOT NULL CHECK (status IN ('queued', 'sent', 'failed', 'uncertain', 'suppressed', 'no_match', 'cancelled')),
    detail_code TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (owner_user_id, message_id)
);

CREATE INDEX IF NOT EXISTS idx_auto_reply_cooldown
    ON auto_reply_events(owner_user_id, auto_reply_id, sms_number, remote_number, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_auto_reply_event_queue
    ON auto_reply_events(status, created_at);
