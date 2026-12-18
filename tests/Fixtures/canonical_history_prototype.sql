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
