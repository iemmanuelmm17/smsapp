-- Phase 4 outbound queue, ownership claims, per-recipient scheduling, and quiet-hours preferences.
ALTER TABLE scheduled_messages ADD COLUMN message_type TEXT NOT NULL DEFAULT 'sms' CHECK (message_type IN ('sms', 'mms'));
ALTER TABLE scheduled_messages ADD COLUMN recipients_json TEXT NOT NULL DEFAULT '[]';
ALTER TABLE scheduled_messages ADD COLUMN session_id TEXT;
ALTER TABLE scheduled_messages ADD COLUMN idempotency_key TEXT;
ALTER TABLE scheduled_messages ADD COLUMN max_attempts INTEGER NOT NULL DEFAULT 5 CHECK (max_attempts BETWEEN 1 AND 20);
ALTER TABLE scheduled_messages ADD COLUMN claim_token TEXT;

ALTER TABLE campaigns ADD COLUMN next_send_at TEXT;
ALTER TABLE campaigns ADD COLUMN claim_token TEXT;
ALTER TABLE campaign_recipients ADD COLUMN idempotency_key TEXT;
ALTER TABLE campaign_recipients ADD COLUMN claim_token TEXT;
ALTER TABLE campaign_recipients ADD COLUMN claimed_at TEXT;
ALTER TABLE campaign_recipients ADD COLUMN max_attempts INTEGER NOT NULL DEFAULT 5 CHECK (max_attempts BETWEEN 1 AND 20);

CREATE TABLE IF NOT EXISTS messaging_preferences (
    owner_user_id INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
    quiet_hours_enabled INTEGER NOT NULL DEFAULT 0 CHECK (quiet_hours_enabled IN (0, 1)),
    quiet_hours_start TEXT NOT NULL DEFAULT '21:00',
    quiet_hours_end TEXT NOT NULL DEFAULT '08:00',
    timezone TEXT NOT NULL DEFAULT 'UTC',
    updated_at TEXT NOT NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_scheduled_idempotency ON scheduled_messages(idempotency_key) WHERE idempotency_key IS NOT NULL;
CREATE INDEX IF NOT EXISTS idx_scheduled_claim ON scheduled_messages(status, scheduled_at, claimed_at);
CREATE UNIQUE INDEX IF NOT EXISTS idx_campaign_recipient_idempotency ON campaign_recipients(idempotency_key) WHERE idempotency_key IS NOT NULL;
CREATE INDEX IF NOT EXISTS idx_campaign_recipient_claim ON campaign_recipients(status, next_attempt_at, claimed_at);
CREATE INDEX IF NOT EXISTS idx_campaigns_due ON campaigns(status, scheduled_at, next_send_at);
