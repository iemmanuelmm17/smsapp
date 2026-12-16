-- Per-user read-state override for the inbox. last_status remains the provider snapshot.
ALTER TABLE sessions_cache ADD COLUMN local_read_status TEXT
    CHECK (local_read_status IS NULL OR local_read_status IN ('read', 'unread'));
