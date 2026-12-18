-- Inert legacy job snapshots and relationships, not a queue and never read by
-- outbound workers. Snapshot data contains message content and must be covered
-- by the eventual retention, authorization, backup and cutover policies.
CREATE TABLE shared_scheduled_archive (
    legacy_job_id INTEGER PRIMARY KEY,
    legacy_owner_user_id INTEGER NOT NULL,
    snapshot_json TEXT NOT NULL
);
CREATE TABLE shared_scheduled_conversation_links (
    legacy_job_id INTEGER NOT NULL REFERENCES shared_scheduled_archive(legacy_job_id) ON DELETE CASCADE,
    shared_conversation_id INTEGER NOT NULL REFERENCES shared_conversations(id) ON DELETE CASCADE,
    PRIMARY KEY (legacy_job_id, shared_conversation_id)
);
CREATE TABLE shared_scheduled_message_links (
    legacy_job_id INTEGER NOT NULL REFERENCES shared_scheduled_archive(legacy_job_id) ON DELETE CASCADE,
    shared_message_id INTEGER NOT NULL REFERENCES shared_messages(id) ON DELETE CASCADE,
    relation TEXT NOT NULL CHECK (relation IN ('source','sent','automation')),
    legacy_event_id INTEGER,
    CHECK ((relation='automation' AND legacy_event_id IS NOT NULL) OR (relation<>'automation' AND legacy_event_id IS NULL)),
    PRIMARY KEY (legacy_job_id, shared_message_id, relation)
);
