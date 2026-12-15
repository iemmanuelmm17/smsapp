-- Messaging and operations schema. Later phases enable the services that use these tables.
CREATE TABLE IF NOT EXISTS sessions_cache (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    ns_domain TEXT NOT NULL,
    session_id TEXT NOT NULL,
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
    synced_at TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (owner_user_id, session_id),
    UNIQUE (id, owner_user_id)
);

CREATE TABLE IF NOT EXISTS messages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL,
    session_id TEXT NOT NULL,
    ns_message_id TEXT NOT NULL UNIQUE,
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
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (owner_user_id, session_id)
        REFERENCES sessions_cache(owner_user_id, session_id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS media (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    message_id INTEGER REFERENCES messages(id) ON DELETE CASCADE,
    original_name TEXT NOT NULL DEFAULT '',
    mime_type TEXT NOT NULL,
    extension TEXT NOT NULL,
    original_path TEXT NOT NULL,
    compressed_path TEXT,
    thumbnail_path TEXT,
    original_size INTEGER NOT NULL CHECK (original_size >= 0),
    compressed_size INTEGER CHECK (compressed_size >= 0),
    width INTEGER,
    height INTEGER,
    sha256 TEXT NOT NULL,
    created_at TEXT NOT NULL,
    expires_at TEXT
);

CREATE TABLE IF NOT EXISTS folders (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    parent_id INTEGER,
    name TEXT NOT NULL,
    folder_key TEXT NOT NULL,
    is_system INTEGER NOT NULL DEFAULT 0 CHECK (is_system IN (0, 1)),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (owner_user_id, folder_key),
    UNIQUE (id, owner_user_id),
    FOREIGN KEY (parent_id, owner_user_id)
        REFERENCES folders(id, owner_user_id) ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS session_folder (
    owner_user_id INTEGER NOT NULL,
    session_id TEXT NOT NULL,
    folder_id INTEGER NOT NULL,
    updated_at TEXT NOT NULL,
    PRIMARY KEY (owner_user_id, session_id),
    FOREIGN KEY (owner_user_id, session_id)
        REFERENCES sessions_cache(owner_user_id, session_id) ON DELETE CASCADE,
    FOREIGN KEY (folder_id, owner_user_id)
        REFERENCES folders(id, owner_user_id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS contacts_cache (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER REFERENCES users(id) ON DELETE CASCADE,
    ns_contact_id TEXT NOT NULL DEFAULT '',
    scope TEXT NOT NULL CHECK (scope IN ('personal', 'shared', 'app_shared')),
    ns_domain TEXT NOT NULL DEFAULT '',
    full_name TEXT NOT NULL DEFAULT '',
    phone_numbers TEXT NOT NULL DEFAULT '',
    email_addresses TEXT NOT NULL DEFAULT '',
    company TEXT NOT NULL DEFAULT '',
    notes TEXT NOT NULL DEFAULT '',
    tags TEXT NOT NULL DEFAULT '',
    groups_text TEXT NOT NULL DEFAULT '',
    local_opt_status TEXT NOT NULL DEFAULT 'unknown' CHECK (local_opt_status IN ('unknown', 'opted_in', 'opted_out')),
    synced_at TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    CHECK ((scope = 'shared' AND owner_user_id IS NULL) OR (scope <> 'shared' AND owner_user_id IS NOT NULL)),
    UNIQUE (id, owner_user_id)
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_contacts_personal_ns_id
    ON contacts_cache(owner_user_id, ns_contact_id) WHERE scope = 'personal';
CREATE UNIQUE INDEX IF NOT EXISTS idx_contacts_shared_ns_id
    ON contacts_cache(ns_domain, ns_contact_id) WHERE scope = 'shared';

CREATE TABLE IF NOT EXISTS contact_groups (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (owner_user_id, name)
);

CREATE TABLE IF NOT EXISTS contact_group_members (
    group_id INTEGER NOT NULL REFERENCES contact_groups(id) ON DELETE CASCADE,
    contact_id INTEGER NOT NULL REFERENCES contacts_cache(id) ON DELETE CASCADE,
    created_at TEXT NOT NULL,
    PRIMARY KEY (group_id, contact_id)
);

CREATE TABLE IF NOT EXISTS contact_shares (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    contact_id INTEGER NOT NULL REFERENCES contacts_cache(id) ON DELETE CASCADE,
    shared_with_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    permission TEXT NOT NULL CHECK (permission IN ('read', 'edit')),
    created_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
    created_at TEXT NOT NULL,
    UNIQUE (contact_id, shared_with_user_id)
);

CREATE TABLE IF NOT EXISTS scheduled_messages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    sms_number TEXT NOT NULL,
    recipient_number TEXT NOT NULL,
    body TEXT NOT NULL,
    attachment_ids_json TEXT NOT NULL DEFAULT '[]',
    scheduled_at TEXT NOT NULL,
    timezone TEXT NOT NULL,
    recurrence_rule TEXT,
    status TEXT NOT NULL DEFAULT 'queued' CHECK (status IN ('queued', 'claimed', 'sent', 'failed', 'cancelled')),
    attempts INTEGER NOT NULL DEFAULT 0,
    max_lateness_seconds INTEGER NOT NULL DEFAULT 86400,
    claimed_at TEXT,
    sent_at TEXT,
    last_error_code TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS campaigns (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    sms_number TEXT NOT NULL,
    body TEXT NOT NULL,
    attachment_ids_json TEXT NOT NULL DEFAULT '[]',
    status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'queued', 'running', 'paused', 'completed', 'cancelled', 'failed')),
    consent_confirmed_at TEXT,
    scheduled_at TEXT,
    timezone TEXT NOT NULL DEFAULT 'UTC',
    throttle_per_minute INTEGER NOT NULL DEFAULT 30,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS campaign_recipients (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    campaign_id INTEGER NOT NULL REFERENCES campaigns(id) ON DELETE CASCADE,
    recipient_number TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'queued' CHECK (status IN ('queued', 'sending', 'sent', 'delivered', 'failed', 'opted_out', 'invalid', 'cancelled')),
    attempts INTEGER NOT NULL DEFAULT 0,
    message_id INTEGER REFERENCES messages(id) ON DELETE SET NULL,
    next_attempt_at TEXT,
    last_error_code TEXT,
    sent_at TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (campaign_id, recipient_number)
);

CREATE TABLE IF NOT EXISTS auto_replies (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    sms_number TEXT NOT NULL,
    name TEXT NOT NULL,
    priority INTEGER NOT NULL DEFAULT 100,
    enabled INTEGER NOT NULL DEFAULT 1 CHECK (enabled IN (0, 1)),
    schedule_type TEXT NOT NULL CHECK (schedule_type IN ('date_range', 'weekly')),
    starts_at TEXT,
    ends_at TEXT,
    timezone TEXT NOT NULL,
    message_text TEXT NOT NULL,
    keyword_triggers TEXT NOT NULL DEFAULT '[]',
    cooldown_hours INTEGER NOT NULL DEFAULT 24 CHECK (cooldown_hours >= 0),
    media_id INTEGER REFERENCES media(id) ON DELETE SET NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS auto_reply_windows (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    auto_reply_id INTEGER NOT NULL REFERENCES auto_replies(id) ON DELETE CASCADE,
    day_of_week INTEGER NOT NULL CHECK (day_of_week BETWEEN 0 AND 6),
    enabled INTEGER NOT NULL DEFAULT 0 CHECK (enabled IN (0, 1)),
    start_time TEXT,
    end_time TEXT,
    window_order INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    CHECK ((enabled = 0) OR (start_time IS NOT NULL AND end_time IS NOT NULL))
);

CREATE TABLE IF NOT EXISTS opt_outs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    sms_number TEXT NOT NULL,
    remote_number TEXT NOT NULL,
    source TEXT NOT NULL,
    opted_out_at TEXT NOT NULL,
    opted_in_at TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (owner_user_id, sms_number, remote_number)
);

CREATE TABLE IF NOT EXISTS consent_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    sms_number TEXT NOT NULL,
    remote_number TEXT NOT NULL,
    consent_status TEXT NOT NULL CHECK (consent_status IN ('opted_in', 'opted_out', 'revoked')),
    source TEXT NOT NULL,
    consent_text TEXT NOT NULL DEFAULT '',
    source_ip_hash TEXT,
    occurred_at TEXT NOT NULL,
    retained_until TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS notification_settings (
    owner_user_id INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
    enabled INTEGER NOT NULL DEFAULT 0 CHECK (enabled IN (0, 1)),
    enabled_sms_numbers TEXT NOT NULL DEFAULT '[]',
    digest_minutes INTEGER NOT NULL DEFAULT 0,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS notification_emails (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    email TEXT NOT NULL,
    is_primary INTEGER NOT NULL DEFAULT 0 CHECK (is_primary IN (0, 1)),
    verified_at TEXT,
    created_at TEXT NOT NULL,
    UNIQUE (owner_user_id, email)
);

CREATE TABLE IF NOT EXISTS jobs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    job_type TEXT NOT NULL,
    owner_user_id INTEGER REFERENCES users(id) ON DELETE CASCADE,
    payload_ciphertext BLOB NOT NULL,
    status TEXT NOT NULL DEFAULT 'queued' CHECK (status IN ('queued', 'running', 'retry', 'completed', 'failed', 'cancelled')),
    attempts INTEGER NOT NULL DEFAULT 0,
    max_attempts INTEGER NOT NULL DEFAULT 8,
    next_attempt_at TEXT NOT NULL,
    locked_at TEXT,
    locked_by TEXT,
    last_error_code TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS webhook_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    model TEXT NOT NULL CHECK (model IN ('message', 'messagesession')),
    dedupe_key TEXT NOT NULL,
    payload_ciphertext BLOB NOT NULL,
    status TEXT NOT NULL DEFAULT 'queued' CHECK (status IN ('queued', 'processing', 'processed', 'failed', 'ignored')),
    attempts INTEGER NOT NULL DEFAULT 0,
    received_at TEXT NOT NULL,
    processed_at TEXT,
    last_error_code TEXT,
    UNIQUE (model, dedupe_key)
);

CREATE TABLE IF NOT EXISTS ns_subscriptions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    external_id TEXT NOT NULL UNIQUE,
    model TEXT NOT NULL CHECK (model IN ('message', 'messagesession')),
    subscription_domain TEXT NOT NULL,
    subscription_user TEXT NOT NULL DEFAULT '',
    post_url_hash TEXT NOT NULL,
    expires_at TEXT,
    preferred_server TEXT,
    status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'missing', 'expired', 'error')),
    last_verified_at TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_sessions_owner_last ON sessions_cache(owner_user_id, last_timestamp DESC, session_id DESC);
CREATE INDEX IF NOT EXISTS idx_sessions_domain ON sessions_cache(ns_domain, owner_user_id);
CREATE INDEX IF NOT EXISTS idx_messages_session_time ON messages(owner_user_id, session_id, occurred_at DESC, id DESC);
CREATE INDEX IF NOT EXISTS idx_messages_direction_status ON messages(owner_user_id, direction, status, occurred_at DESC);
CREATE INDEX IF NOT EXISTS idx_messages_numbers ON messages(owner_user_id, from_num, to_num);
CREATE INDEX IF NOT EXISTS idx_media_message ON media(message_id);
CREATE INDEX IF NOT EXISTS idx_folders_owner_parent ON folders(owner_user_id, parent_id, name);
CREATE INDEX IF NOT EXISTS idx_contacts_owner_name ON contacts_cache(owner_user_id, full_name);
CREATE INDEX IF NOT EXISTS idx_shares_user ON contact_shares(shared_with_user_id, contact_id);
CREATE INDEX IF NOT EXISTS idx_schedule_due ON scheduled_messages(status, scheduled_at);
CREATE INDEX IF NOT EXISTS idx_campaigns_owner_status ON campaigns(owner_user_id, status, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_recipients_queue ON campaign_recipients(status, next_attempt_at);
CREATE INDEX IF NOT EXISTS idx_auto_replies_number ON auto_replies(sms_number, enabled, priority);
CREATE INDEX IF NOT EXISTS idx_opt_out_lookup ON opt_outs(owner_user_id, sms_number, remote_number, opted_in_at);
CREATE INDEX IF NOT EXISTS idx_consent_retention ON consent_log(retained_until);
CREATE INDEX IF NOT EXISTS idx_jobs_due ON jobs(status, next_attempt_at, locked_at);
CREATE INDEX IF NOT EXISTS idx_webhook_queue ON webhook_events(status, received_at);
CREATE INDEX IF NOT EXISTS idx_subscriptions_expiry ON ns_subscriptions(status, expires_at);
