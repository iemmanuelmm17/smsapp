-- Dormant attachment metadata and message links only. No app route serves these
-- files; staging, cutover, access checks and crash cleanup are not enabled.
CREATE TABLE shared_media_archive (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    legacy_media_id INTEGER NOT NULL UNIQUE,
    original_name TEXT NOT NULL,
    mime_type TEXT NOT NULL,
    extension TEXT NOT NULL,
    original_size INTEGER NOT NULL CHECK (original_size >= 0),
    compressed_size INTEGER CHECK (compressed_size >= 0),
    width INTEGER,
    height INTEGER,
    sha256 TEXT NOT NULL,
    created_at TEXT NOT NULL,
    expires_at TEXT
);
CREATE TABLE shared_media_archive_links (
    shared_media_id INTEGER NOT NULL REFERENCES shared_media_archive(id) ON DELETE CASCADE,
    shared_message_id INTEGER NOT NULL REFERENCES shared_messages(id) ON DELETE CASCADE,
    link_kind TEXT NOT NULL CHECK (link_kind IN ('direct', 'linked')),
    linked_at TEXT,
    PRIMARY KEY (shared_media_id, shared_message_id, link_kind)
);
CREATE INDEX idx_shared_media_archive_message ON shared_media_archive_links(shared_message_id, shared_media_id);
