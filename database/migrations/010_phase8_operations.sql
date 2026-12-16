-- Phase 8: retain webhook deduplication hashes while purging aged terminal payload bodies.
ALTER TABLE webhook_events ADD COLUMN payload_purged_at TEXT;

CREATE INDEX IF NOT EXISTS idx_webhook_payload_retention
    ON webhook_events(status, received_at, payload_purged_at);
