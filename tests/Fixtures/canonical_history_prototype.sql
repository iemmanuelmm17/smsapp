-- Test-only experiment; never applied by application migrations.
-- Independent from app-user records; not a deployable history schema.
CREATE TABLE prototype_conversations (
    id INTEGER PRIMARY KEY,
    identity_id INTEGER NOT NULL REFERENCES provider_identities(id) ON DELETE RESTRICT,
    sms_number_id INTEGER NOT NULL REFERENCES sms_numbers(id) ON DELETE RESTRICT,
    provider_session_id TEXT NOT NULL,
    session_snapshot TEXT NOT NULL,
    folder_snapshot TEXT,
    UNIQUE(identity_id, provider_session_id)
);
CREATE TABLE prototype_messages (
    id INTEGER PRIMARY KEY,
    conversation_id INTEGER NOT NULL REFERENCES prototype_conversations(id) ON DELETE CASCADE,
    provider_message_id TEXT NOT NULL UNIQUE,
    message_snapshot TEXT NOT NULL
);
-- Metadata and link experiment only: the actual private files are not copied.
CREATE TABLE prototype_media (
    id INTEGER PRIMARY KEY,
    legacy_media_id INTEGER NOT NULL UNIQUE,
    media_snapshot TEXT NOT NULL
);
CREATE TABLE prototype_media_links (
    media_id INTEGER NOT NULL REFERENCES prototype_media(id) ON DELETE CASCADE,
    message_id INTEGER NOT NULL REFERENCES prototype_messages(id) ON DELETE CASCADE,
    link_kind TEXT NOT NULL CHECK (link_kind IN ('direct', 'linked')),
    linked_at TEXT,
    PRIMARY KEY(media_id, message_id, link_kind)
);
-- Snapshot only, deliberately disconnected from any delivery worker.
CREATE TABLE prototype_notifications (
    id INTEGER PRIMARY KEY,
    legacy_notification_id INTEGER NOT NULL UNIQUE,
    recipient_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    message_id INTEGER NOT NULL REFERENCES prototype_messages(id) ON DELETE CASCADE,
    notification_snapshot TEXT NOT NULL,
    UNIQUE(recipient_user_id, message_id)
);
