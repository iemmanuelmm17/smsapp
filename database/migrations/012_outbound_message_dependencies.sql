ALTER TABLE scheduled_messages
    ADD COLUMN depends_on_id INTEGER REFERENCES scheduled_messages(id) ON DELETE CASCADE;

CREATE INDEX IF NOT EXISTS idx_scheduled_message_dependency
    ON scheduled_messages(depends_on_id, status, scheduled_at);
