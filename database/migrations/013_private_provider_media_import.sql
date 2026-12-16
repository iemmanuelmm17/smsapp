-- Track bounded attempts to copy provider-hosted MMS images into private storage.
CREATE TABLE IF NOT EXISTS message_media_import_attempts (
    owner_user_id INTEGER NOT NULL,
    message_id INTEGER NOT NULL,
    attempted_at TEXT NOT NULL,
    result TEXT NOT NULL CHECK (result IN ('pending', 'imported', 'unavailable', 'rejected')),
    PRIMARY KEY (owner_user_id, message_id),
    FOREIGN KEY (message_id, owner_user_id)
        REFERENCES messages(id, owner_user_id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_message_media_import_attempted
    ON message_media_import_attempts(owner_user_id, attempted_at);
