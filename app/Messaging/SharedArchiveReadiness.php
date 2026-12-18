<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;

/**
 * Aggregate read-only diagnostics for currently populated archive rows.
 * The caller must provide a consistent read transaction. No file, identity,
 * authorization, provider chronology or production cutover is validated.
 */
final class SharedArchiveReadiness
{
    public function __construct(private readonly PDO $pdo) {}

    /** @return array<string,int> Counts can overlap; no IDs, addresses, timestamps or bodies. */
    public function inspect(): array
    {
        $result = array_fill_keys([
            'archive_conversations', 'visible_conversations', 'hidden_conversations',
            'visible_missing_conversation_timestamps', 'visible_unparseable_conversation_timestamps',
            'visible_oversized_conversation_timestamps', 'visible_nonstandard_folders',
            'visible_messages', 'visible_unparseable_message_timestamps', 'visible_oversized_message_timestamps',
            'visible_inbound_preview_over_bytes', 'visible_snapshots_over_message_limit', 'visible_snapshots_over_byte_limit',
        ], 0);
        $result['archive_conversations'] = (int) $this->pdo->query('SELECT COUNT(*) FROM shared_conversations')->fetchColumn();
        $conversations = $this->pdo->query(
            "SELECT COUNT(*) AS total,
                COALESCE(SUM(CASE WHEN last_timestamp IS NULL THEN 1 ELSE 0 END),0) AS missing,
                COALESCE(SUM(CASE WHEN last_timestamp IS NOT NULL AND julianday(last_timestamp) IS NULL THEN 1 ELSE 0 END),0) AS unparseable,
                COALESCE(SUM(CASE WHEN length(CAST(last_timestamp AS BLOB)) > 256 THEN 1 ELSE 0 END),0) AS oversized,
                COALESCE(SUM(CASE WHEN folder_key IS NOT NULL AND folder_key NOT IN ('inbox','spam','deleted') THEN 1 ELSE 0 END),0) AS folders
             FROM shared_conversations WHERE local_deleted_at IS NULL AND remote_deleted_at IS NULL"
        )->fetch(PDO::FETCH_ASSOC);
        $result['visible_conversations'] = (int) $conversations['total'];
        $result['hidden_conversations'] = $result['archive_conversations'] - $result['visible_conversations'];
        $result['visible_missing_conversation_timestamps'] = (int) $conversations['missing'];
        $result['visible_unparseable_conversation_timestamps'] = (int) $conversations['unparseable'];
        $result['visible_oversized_conversation_timestamps'] = (int) $conversations['oversized'];
        $result['visible_nonstandard_folders'] = (int) $conversations['folders'];

        $messages = $this->pdo->query(
            "SELECT COUNT(*) AS total,
                COALESCE(SUM(CASE WHEN julianday(m.occurred_at) IS NULL THEN 1 ELSE 0 END),0) AS unparseable,
                COALESCE(SUM(CASE WHEN length(CAST(m.occurred_at AS BLOB)) > 256 THEN 1 ELSE 0 END),0) AS oversized,
                COALESCE(SUM(CASE WHEN m.direction = 'inbound' AND
                    length(CAST(m.type AS BLOB)) + length(CAST(m.text AS BLOB)) +
                    length(CAST(m.from_num AS BLOB)) + length(CAST(m.to_num AS BLOB)) +
                    length(CAST(m.occurred_at AS BLOB)) > 8192 THEN 1 ELSE 0 END),0) AS preview_oversized
             FROM shared_messages m JOIN shared_conversations c ON c.id = m.conversation_id
             WHERE m.deleted_at IS NULL AND c.local_deleted_at IS NULL AND c.remote_deleted_at IS NULL"
        )->fetch(PDO::FETCH_ASSOC);
        $result['visible_messages'] = (int) $messages['total'];
        $result['visible_unparseable_message_timestamps'] = (int) $messages['unparseable'];
        $result['visible_oversized_message_timestamps'] = (int) $messages['oversized'];
        $result['visible_inbound_preview_over_bytes'] = (int) $messages['preview_oversized'];

        // Match the snapshot's selected field/count limits, including header bytes.
        // This is an aggregate read, not a generation of private snapshots.
        $snapshots = $this->pdo->query(
            "SELECT COUNT(m.id) AS message_count,
                length(CAST(c.provider_session_id AS BLOB)) + length(CAST(c.ns_domain AS BLOB)) +
                length(CAST(c.remote AS BLOB)) + length(CAST(c.smsani AS BLOB)) +
                length(CAST(c.session_name AS BLOB)) + length(CAST(c.participants AS BLOB)) +
                length(CAST(COALESCE(c.local_read_status,c.last_status) AS BLOB)) +
                length(CAST(COALESCE(c.folder_key,'inbox') AS BLOB)) +
                COALESCE(SUM(CASE WHEN m.id IS NOT NULL THEN
                    length(CAST(m.ns_message_id AS BLOB)) + length(CAST(m.direction AS BLOB)) +
                    length(CAST(m.type AS BLOB)) + length(CAST(m.status AS BLOB)) +
                    length(CAST(m.text AS BLOB)) + length(CAST(m.from_num AS BLOB)) +
                    length(CAST(m.to_num AS BLOB)) + length(CAST(m.media_type AS BLOB)) +
                    length(CAST(m.occurred_at AS BLOB)) ELSE 0 END),0) AS selected_bytes
             FROM shared_conversations c LEFT JOIN shared_messages m ON m.conversation_id = c.id AND m.deleted_at IS NULL
             WHERE c.local_deleted_at IS NULL AND c.remote_deleted_at IS NULL GROUP BY c.id"
        );
        while ($row = $snapshots->fetch(PDO::FETCH_ASSOC)) {
            if ((int) $row['message_count'] > 5000) $result['visible_snapshots_over_message_limit']++;
            if ((int) $row['selected_bytes'] > 5_242_880) $result['visible_snapshots_over_byte_limit']++;
        }
        return $result;
    }
}
