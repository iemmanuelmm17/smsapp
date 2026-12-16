-- Phase 9: connect private uploaded media to provider-confirmed outbound messages.
ALTER TABLE scheduled_messages ADD COLUMN provider_message_id TEXT;
ALTER TABLE scheduled_messages ADD COLUMN message_id INTEGER REFERENCES messages(id) ON DELETE SET NULL;
ALTER TABLE campaign_recipients ADD COLUMN provider_message_id TEXT;

CREATE UNIQUE INDEX IF NOT EXISTS idx_messages_id_owner ON messages(id, owner_user_id);
CREATE UNIQUE INDEX IF NOT EXISTS idx_media_id_owner ON media(id, owner_user_id);
CREATE INDEX IF NOT EXISTS idx_scheduled_provider_message ON scheduled_messages(owner_user_id, provider_message_id);
CREATE INDEX IF NOT EXISTS idx_campaign_recipient_provider_message ON campaign_recipients(provider_message_id);
CREATE INDEX IF NOT EXISTS idx_scheduled_media_claimed ON scheduled_messages(owner_user_id, sms_number, status, claimed_at);
CREATE INDEX IF NOT EXISTS idx_campaign_media_claimed ON campaign_recipients(campaign_id, status, claimed_at);

CREATE TABLE IF NOT EXISTS message_media (
    owner_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    message_id INTEGER NOT NULL,
    media_id INTEGER NOT NULL,
    created_at TEXT NOT NULL,
    PRIMARY KEY (owner_user_id, message_id, media_id),
    FOREIGN KEY (message_id, owner_user_id)
        REFERENCES messages(id, owner_user_id) ON DELETE CASCADE,
    FOREIGN KEY (media_id, owner_user_id)
        REFERENCES media(id, owner_user_id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_message_media_lookup ON message_media(owner_user_id, message_id, media_id);
CREATE INDEX IF NOT EXISTS idx_message_media_asset ON message_media(owner_user_id, media_id, message_id);
