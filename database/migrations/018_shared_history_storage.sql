-- Dormant owner-independent storage foundation. Empty on upgrade: no history is
-- copied and no production route, worker or provider sync uses these tables.
-- Never treat rows as authorized until number-assignment checks are integrated.
CREATE TABLE shared_conversations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    identity_id INTEGER NOT NULL REFERENCES provider_identities(id) ON DELETE RESTRICT,
    sms_number_id INTEGER NOT NULL REFERENCES sms_numbers(id) ON DELETE RESTRICT,
    provider_session_id TEXT NOT NULL CHECK (length(provider_session_id) BETWEEN 1 AND 255),
    legacy_session_row_id INTEGER UNIQUE,
    ns_domain TEXT NOT NULL,
    remote TEXT NOT NULL DEFAULT '',
    smsani TEXT NOT NULL DEFAULT '',
    last_timestamp TEXT,
    start_timestamp TEXT,
    last_mesg TEXT NOT NULL DEFAULT '',
    last_sender TEXT NOT NULL DEFAULT '',
    last_status TEXT NOT NULL DEFAULT '',
    muted TEXT NOT NULL DEFAULT 'no',
    last_email TEXT NOT NULL DEFAULT '',
    rx_hostname TEXT NOT NULL DEFAULT '',
    term_queue TEXT,
    queue_status TEXT,
    queue_session_id TEXT,
    agent_start_timestamp TEXT,
    last_mesg_type TEXT NOT NULL DEFAULT 'sms',
    last_mesg_media_type TEXT NOT NULL DEFAULT '',
    last_mesg_media_size INTEGER NOT NULL DEFAULT 0 CHECK (last_mesg_media_size >= 0),
    session_type TEXT NOT NULL DEFAULT 'sms',
    session_name TEXT NOT NULL DEFAULT '',
    participants TEXT NOT NULL DEFAULT '',
    last_update_sec INTEGER,
    last_agent_pickup_sec INTEGER,
    local_deleted_at TEXT,
    remote_deleted_at TEXT,
    local_read_status TEXT CHECK (local_read_status IS NULL OR local_read_status IN ('read', 'unread')),
    folder_key TEXT,
    synced_at TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (identity_id, provider_session_id)
);

CREATE TRIGGER shared_conversations_identity_insert BEFORE INSERT ON shared_conversations
WHEN NOT EXISTS (
    SELECT 1 FROM provider_identities i JOIN sms_numbers n
      ON n.owner_ns_user = i.ns_user AND n.ns_domain = i.ns_domain
    WHERE i.id = NEW.identity_id AND n.id = NEW.sms_number_id AND NEW.ns_domain = i.ns_domain
)
BEGIN SELECT RAISE(ABORT, 'shared_conversation_identity_mismatch'); END;
CREATE TRIGGER shared_conversations_identity_update BEFORE UPDATE OF identity_id, sms_number_id, ns_domain ON shared_conversations
WHEN NOT EXISTS (
    SELECT 1 FROM provider_identities i JOIN sms_numbers n
      ON n.owner_ns_user = i.ns_user AND n.ns_domain = i.ns_domain
    WHERE i.id = NEW.identity_id AND n.id = NEW.sms_number_id AND NEW.ns_domain = i.ns_domain
)
BEGIN SELECT RAISE(ABORT, 'shared_conversation_identity_mismatch'); END;

CREATE TABLE shared_messages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    conversation_id INTEGER NOT NULL REFERENCES shared_conversations(id) ON DELETE CASCADE,
    legacy_message_id INTEGER UNIQUE,
    ns_message_id TEXT NOT NULL UNIQUE CHECK (length(ns_message_id) BETWEEN 1 AND 255),
    direction TEXT NOT NULL CHECK (direction IN ('inbound', 'outbound')),
    type TEXT NOT NULL DEFAULT 'sms',
    status_raw TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'unknown',
    text TEXT NOT NULL DEFAULT '',
    from_num TEXT NOT NULL DEFAULT '',
    to_num TEXT NOT NULL DEFAULT '',
    provider_error_code TEXT,
    provider_error_message TEXT,
    media_type TEXT NOT NULL DEFAULT '',
    media_size INTEGER NOT NULL DEFAULT 0 CHECK (media_size >= 0),
    occurred_at TEXT NOT NULL,
    deleted_at TEXT,
    source TEXT NOT NULL DEFAULT 'netsapiens',
    status_updated_at TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX idx_shared_conversations_identity_time ON shared_conversations(identity_id, last_timestamp DESC, id DESC);
CREATE INDEX idx_shared_conversations_number_time ON shared_conversations(sms_number_id, last_timestamp DESC, id DESC);
CREATE INDEX idx_shared_messages_conversation_time ON shared_messages(conversation_id, occurred_at DESC, id DESC);
