<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Non-routed dry-run summary. Not an authorization check or executable migration.
 * Counts include deleted messages; neither content nor media paths are returned.
 */
final class CanonicalHistoryPlan
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array<string,mixed> */
    public function inspect(int $identityId, string $sessionId): array
    {
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $resolution = (new CanonicalHistoryResolver($this->pdo))->resolve($identityId, $sessionId);
            if ($resolution['status'] !== 'resolved') {
                throw new RuntimeException('Conversation cannot be planned: ' . $resolution['status']);
            }
            $ownerId = $resolution['owner_user_id'];
            $params = [':owner' => $ownerId, ':session' => $sessionId];
            $session = $this->pdo->prepare(
                'SELECT s.id, s.local_read_status, s.local_deleted_at, s.remote_deleted_at, s.last_status,
                        sf.folder_id, f.folder_key
                 FROM sessions_cache s
                 LEFT JOIN session_folder sf ON sf.owner_user_id = s.owner_user_id AND sf.session_id = s.session_id
                 LEFT JOIN folders f ON f.id = sf.folder_id AND f.owner_user_id = sf.owner_user_id
                 WHERE s.owner_user_id = :owner AND s.session_id = :session'
            );
            $session->execute($params);
            $row = $session->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || ($row['folder_id'] !== null && $row['folder_key'] === null)) {
                throw new RuntimeException('Conversation state cannot be planned.');
            }
            $queries = [
                'messages' => 'SELECT COUNT(*) FROM messages WHERE owner_user_id = :owner AND session_id = :session',
                'deleted_messages' => 'SELECT COUNT(*) FROM messages WHERE owner_user_id = :owner AND session_id = :session AND deleted_at IS NOT NULL',
                'direct_media_links' => 'SELECT COUNT(*) FROM media a JOIN messages m ON m.id = a.message_id AND m.owner_user_id = a.owner_user_id WHERE m.owner_user_id = :owner AND m.session_id = :session',
                'message_media_links' => 'SELECT COUNT(*) FROM message_media mm JOIN messages m ON m.id = mm.message_id AND m.owner_user_id = mm.owner_user_id WHERE m.owner_user_id = :owner AND m.session_id = :session',
                'smtp_notifications' => 'SELECT COUNT(*) FROM smtp_notifications n JOIN messages m ON m.id = n.message_id WHERE m.owner_user_id = :owner AND m.session_id = :session',
                'scheduled_reply_jobs' => 'SELECT COUNT(*) FROM scheduled_messages WHERE owner_user_id = :owner AND session_id = :session',
                'campaign_message_references' => 'SELECT COUNT(*) FROM campaign_recipients r JOIN messages m ON m.id = r.message_id WHERE m.owner_user_id = :owner AND m.session_id = :session',
            ];
            $counts = [];
            foreach ($queries as $name => $sql) {
                $query = $this->pdo->prepare($sql);
                $query->execute($params);
                $counts[$name] = (int) $query->fetchColumn();
            }
            $result = [
                'identity_id' => $identityId,
                'sms_number_id' => $resolution['sms_number_id'],
                'legacy_owner_id' => $ownerId,
                'legacy_session_row_id' => (int) $row['id'],
                'local_read_status' => $row['local_read_status'],
                'provider_read_status' => $row['last_status'],
                'locally_deleted' => $row['local_deleted_at'] !== null,
                'remotely_deleted' => $row['remote_deleted_at'] !== null,
                'folder_key' => $row['folder_key'],
                'counts' => $counts,
            ];
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
            return $result;
        } catch (Throwable $e) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
