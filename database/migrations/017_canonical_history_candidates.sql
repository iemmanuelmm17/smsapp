-- Dormant staging catalog, not canonical storage or an authorization source.
-- Empty on upgrade; never populated by production routes. Deleting a legacy
-- record deletes its candidate rather than changing existing delete behavior.
CREATE TABLE canonical_history_candidates (
    identity_id INTEGER NOT NULL REFERENCES provider_identities(id) ON DELETE CASCADE,
    session_id TEXT NOT NULL,
    legacy_owner_id INTEGER NOT NULL,
    sms_number_id INTEGER NOT NULL REFERENCES sms_numbers(id) ON DELETE CASCADE,
    staged_at TEXT NOT NULL,
    PRIMARY KEY (identity_id, session_id),
    UNIQUE (legacy_owner_id, session_id),
    FOREIGN KEY (legacy_owner_id, session_id)
        REFERENCES sessions_cache(owner_user_id, session_id) ON DELETE CASCADE
);
