-- Inert historical snapshots; they are not used by media import or automation workers.
CREATE TABLE shared_media_import_archive (
    shared_message_id INTEGER PRIMARY KEY REFERENCES shared_messages(id) ON DELETE CASCADE,
    legacy_message_id INTEGER NOT NULL UNIQUE,
    legacy_owner_user_id INTEGER NOT NULL,
    attempted_at TEXT NOT NULL,
    result TEXT NOT NULL CHECK (result IN ('pending','imported','unavailable','rejected'))
);
CREATE TABLE shared_automation_archive (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    legacy_event_id INTEGER NOT NULL UNIQUE,
    legacy_owner_user_id INTEGER NOT NULL,
    shared_message_id INTEGER NOT NULL REFERENCES shared_messages(id) ON DELETE CASCADE,
    sms_number TEXT NOT NULL,
    remote_number TEXT NOT NULL,
    event_kind TEXT NOT NULL CHECK (event_kind IN ('stop','start','help','auto_reply','no_match')),
    legacy_auto_reply_id INTEGER,
    legacy_scheduled_message_id INTEGER,
    status TEXT NOT NULL CHECK (status IN ('queued','sent','failed','uncertain','suppressed','no_match','cancelled')),
    detail_code TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (legacy_owner_user_id, shared_message_id)
);
