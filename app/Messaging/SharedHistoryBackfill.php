<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Dormant, non-routed, one-conversation copy experiment. Not a cutover or an
 * authorization mechanism. Existing owner-scoped data is never modified.
 * Do not call on production data: dependent-record and sync migration remain
 * incomplete and the copied tables are not kept in sync.
 */
final class SharedHistoryBackfill
{
    private const SESSION_FIELDS = [
        'ns_domain','remote','smsani','last_timestamp','start_timestamp','last_mesg','last_sender','last_status',
        'muted','last_email','rx_hostname','term_queue','queue_status','queue_session_id','agent_start_timestamp',
        'last_mesg_type','last_mesg_media_type','last_mesg_media_size','session_type','session_name','participants',
        'last_update_sec','last_agent_pickup_sec','local_deleted_at','remote_deleted_at','local_read_status',
        'synced_at','created_at','updated_at',
    ];
    private const MESSAGE_FIELDS = [
        'ns_message_id','direction','type','status_raw','status','text','from_num','to_num','provider_error_code',
        'provider_error_message','media_type','media_size','occurred_at','deleted_at','source','status_updated_at',
        'created_at','updated_at',
    ];

    private const NOTIFICATION_FIELDS = [
        'status','attempts','retry_count','next_attempt_at','claimed_at','claim_token','sent_at',
        'last_error_code','created_at','updated_at',
    ];

    public function __construct(private readonly PDO $pdo, private readonly ?SharedMediaStager $mediaStager = null) {}

    /** @return array{conversation_id:int,messages:int,existing:bool} */
    public function copy(int $identityId, string $sessionId): array
    {
        if ($this->pdo->inTransaction() || (int) $this->pdo->query('PRAGMA foreign_keys')->fetchColumn() !== 1) {
            throw new RuntimeException('Backfill requires its own transaction and enabled foreign keys.');
        }
        $this->pdo->beginTransaction();
        try {
            // A newer schema could introduce dependencies this experiment does not know about.
            $versions = $this->pdo->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
            if (count($versions) !== 22 || end($versions) !== '022_shared_dependency_archives.sql') {
                throw new RuntimeException('Unsupported migration version.');
            }
            $plan = (new CanonicalHistoryPlan($this->pdo))->inspect($identityId, $sessionId);
            $owner = $plan['legacy_owner_id'];
            $params = [':owner'=>$owner, ':session'=>$sessionId];
            $this->assertSupported($params);
            $source = $this->pdo->prepare('SELECT * FROM sessions_cache WHERE owner_user_id=:owner AND session_id=:session');
            $source->execute($params);
            $row = $source->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || (int) $row['id'] !== $plan['legacy_session_row_id']) {
                throw new RuntimeException('Source conversation changed.');
            }
            $conversation = ['identity_id'=>$identityId, 'sms_number_id'=>$plan['sms_number_id'],
                'provider_session_id'=>$sessionId, 'legacy_session_row_id'=>(int) $row['id'], 'folder_key'=>$plan['folder_key']];
            foreach (self::SESSION_FIELDS as $field) $conversation[$field] = $row[$field];
            $find = $this->pdo->prepare('SELECT * FROM shared_conversations WHERE identity_id=:identity AND provider_session_id=:session');
            $find->execute([':identity'=>$identityId, ':session'=>$sessionId]);
            $existingRow = $find->fetch(PDO::FETCH_ASSOC);
            $existing = is_array($existingRow);
            if ($existing) {
                $this->assertSame($conversation, $existingRow);
                $conversationId = (int) $existingRow['id'];
            } else {
                $conversationId = $this->insert('shared_conversations', $conversation);
            }
            $messages = $this->pdo->prepare('SELECT * FROM messages WHERE owner_user_id=:owner AND session_id=:session ORDER BY id');
            $messages->execute($params);
            $findMessage = $this->pdo->prepare('SELECT * FROM shared_messages WHERE ns_message_id=:message');
            $messageCount = 0;
            while ($message = $messages->fetch(PDO::FETCH_ASSOC)) {
                $values = ['conversation_id'=>$conversationId, 'legacy_message_id'=>(int) $message['id']];
                foreach (self::MESSAGE_FIELDS as $field) $values[$field] = $message[$field];
                $findMessage->execute([':message'=>$message['ns_message_id']]);
                $target = $findMessage->fetch(PDO::FETCH_ASSOC);
                if (is_array($target)) {
                    $this->assertSame($values, $target);
                    $sharedMessageId = (int) $target['id'];
                } else {
                    $sharedMessageId = $this->insert('shared_messages', $values);
                }
                $this->archiveNotifications((int) $message['id'], $sharedMessageId);
                $this->archiveDependencies((int) $message['id'], $sharedMessageId);
                $this->archiveMedia((int) $message['id'], $sharedMessageId);
                $messageCount++;
            }
            $count = $this->pdo->prepare('SELECT COUNT(*) FROM shared_messages WHERE conversation_id=:conversation');
            $count->execute([':conversation'=>$conversationId]);
            if ((int) $count->fetchColumn() !== $messageCount) {
                throw new RuntimeException('Target contains unexpected messages.');
            }
            $this->pdo->commit();
            return ['conversation_id'=>$conversationId, 'messages'=>$messageCount, 'existing'=>$existing];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /** @param array<string,int|string> $params */
    private function assertSupported(array $params): void
    {
        $folder = $this->pdo->prepare("SELECT f.folder_key, f.is_system FROM session_folder sf LEFT JOIN folders f ON f.id=sf.folder_id AND f.owner_user_id=sf.owner_user_id WHERE sf.owner_user_id=:owner AND sf.session_id=:session");
        $folder->execute($params);
        $row = $folder->fetch(PDO::FETCH_ASSOC);
        if (is_array($row) && ((int) $row['is_system'] !== 1 || !in_array($row['folder_key'], ['inbox','spam','deleted'], true))) {
            throw new RuntimeException('Unsupported folder state.');
        }
        $messageIds = 'SELECT id FROM messages WHERE owner_user_id=:owner AND session_id=:session';
        $checks = [
            "SELECT 1 FROM auto_reply_events WHERE scheduled_message_id IS NOT NULL AND message_id IN ($messageIds) LIMIT 1",
            "SELECT 1 FROM campaign_recipients WHERE message_id IN ($messageIds) LIMIT 1",
            "SELECT 1 FROM scheduled_messages WHERE source_message_id IN ($messageIds) LIMIT 1",
            "SELECT 1 FROM scheduled_messages WHERE message_id IN ($messageIds) LIMIT 1",
            'SELECT 1 FROM scheduled_messages WHERE owner_user_id=:owner AND session_id=:session LIMIT 1',
        ];
        if ($this->mediaStager === null) {
            $checks[] = "SELECT 1 FROM media WHERE message_id IN ($messageIds) LIMIT 1";
            $checks[] = "SELECT 1 FROM message_media WHERE message_id IN ($messageIds) LIMIT 1";
        }
        foreach ($checks as $sql) {
            $query = $this->pdo->prepare($sql);
            $query->execute($params);
            if ($query->fetchColumn() !== false) throw new RuntimeException('Unsupported legacy dependency.');
        }
    }

    /** Preserve inert snapshots only; no import or automation worker reads these tables. */
    private function archiveDependencies(int $legacyMessageId, int $sharedMessageId): void
    {
        $source = $this->pdo->prepare('SELECT * FROM message_media_import_attempts WHERE message_id=:id');
        $source->execute([':id'=>$legacyMessageId]);
        $find = $this->pdo->prepare('SELECT * FROM shared_media_import_archive WHERE shared_message_id=:id');
        $find->execute([':id'=>$sharedMessageId]);
        $attempt = $source->fetch(PDO::FETCH_ASSOC); $existing = $find->fetch(PDO::FETCH_ASSOC);
        if (is_array($attempt)) {
            $values = ['shared_message_id'=>$sharedMessageId, 'legacy_message_id'=>$legacyMessageId,
                'legacy_owner_user_id'=>(int) $attempt['owner_user_id'], 'attempted_at'=>$attempt['attempted_at'], 'result'=>$attempt['result']];
            if (is_array($existing)) $this->assertSame($values, $existing);
            else $this->insert('shared_media_import_archive', $values);
        } elseif (is_array($existing)) {
            throw new RuntimeException('Unexpected media import snapshot.');
        }
        $events = $this->pdo->prepare('SELECT * FROM auto_reply_events WHERE message_id=:id ORDER BY id');
        $events->execute([':id'=>$legacyMessageId]);
        $findEvent = $this->pdo->prepare('SELECT * FROM shared_automation_archive WHERE legacy_event_id=:id');
        $count = 0;
        while ($event = $events->fetch(PDO::FETCH_ASSOC)) {
            if ($event['scheduled_message_id'] !== null) throw new RuntimeException('Scheduled automation requires a future migration.');
            $values = ['legacy_event_id'=>(int) $event['id'], 'legacy_owner_user_id'=>(int) $event['owner_user_id'],
                'shared_message_id'=>$sharedMessageId, 'sms_number'=>$event['sms_number'], 'remote_number'=>$event['remote_number'],
                'event_kind'=>$event['event_kind'], 'legacy_auto_reply_id'=>$event['auto_reply_id'],
                'legacy_scheduled_message_id'=>$event['scheduled_message_id'], 'status'=>$event['status'],
                'detail_code'=>$event['detail_code'], 'created_at'=>$event['created_at'], 'updated_at'=>$event['updated_at']];
            $findEvent->execute([':id'=>$event['id']]);
            $existingEvent = $findEvent->fetch(PDO::FETCH_ASSOC);
            if (is_array($existingEvent)) $this->assertSame($values, $existingEvent);
            else $this->insert('shared_automation_archive', $values);
            $count++;
        }
        $target = $this->pdo->prepare('SELECT COUNT(*) FROM shared_automation_archive WHERE shared_message_id=:id');
        $target->execute([':id'=>$sharedMessageId]);
        if ((int) $target->fetchColumn() !== $count) throw new RuntimeException('Unexpected automation snapshots.');
    }

    /** Fixture-only staging, inside the caller's DB transaction; files may survive a rollback. */
    private function archiveMedia(int $legacyMessageId, int $sharedMessageId): void
    {
        $query = $this->pdo->prepare('SELECT id AS media_id FROM media WHERE message_id=:message UNION SELECT media_id FROM message_media WHERE message_id=:message');
        $query->execute([':message'=>$legacyMessageId]);
        $ids = $query->fetchAll(PDO::FETCH_COLUMN);
        if ($ids !== [] && $this->mediaStager === null) throw new RuntimeException('Media staging is not configured.');
        $links = 0;
        if ($this->mediaStager !== null) {
            $archive = new SharedMediaArchive($this->pdo, $this->mediaStager);
            foreach ($ids as $id) $links += $archive->archiveInTransaction($legacyMessageId, (int) $id, $sharedMessageId)['links'];
        }
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM shared_media_archive_links WHERE shared_message_id=:message');
        $count->execute([':message'=>$sharedMessageId]);
        if ((int) $count->fetchColumn() !== $links) throw new RuntimeException('Target contains unexpected media links.');
    }

    /** Snapshot only: rows are never fed to a delivery worker. */
    private function archiveNotifications(int $legacyMessageId, int $sharedMessageId): void
    {
        $query = $this->pdo->prepare('SELECT * FROM smtp_notifications WHERE message_id=:message ORDER BY id');
        $query->execute([':message'=>$legacyMessageId]);
        $find = $this->pdo->prepare('SELECT * FROM shared_notification_archive WHERE legacy_notification_id=:id');
        $notificationCount = 0;
        while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
            $values = ['legacy_notification_id'=>(int) $row['id'], 'recipient_user_id'=>(int) $row['owner_user_id'], 'shared_message_id'=>$sharedMessageId];
            foreach (self::NOTIFICATION_FIELDS as $field) $values[$field] = $row[$field];
            $find->execute([':id'=>$row['id']]);
            $existing = $find->fetch(PDO::FETCH_ASSOC);
            if (is_array($existing)) {
                $this->assertSame($values, $existing);
            } else {
                $this->insert('shared_notification_archive', $values);
            }
            $notificationCount++;
        }
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM shared_notification_archive WHERE shared_message_id=:message');
        $count->execute([':message'=>$sharedMessageId]);
        if ((int) $count->fetchColumn() !== $notificationCount) {
            throw new RuntimeException('Target contains unexpected notification snapshots.');
        }
    }

    /** @param array<string,mixed> $values */
    private function insert(string $table, array $values): int
    {
        $columns = array_keys($values);
        $sql = 'INSERT INTO ' . $table . ' (' . implode(',', $columns) . ') VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')';
        $this->pdo->prepare($sql)->execute(array_values($values));
        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string,mixed> $expected @param array<string,mixed> $actual */
    private function assertSame(array $expected, array $actual): void
    {
        foreach ($expected as $name => $value) {
            if (!array_key_exists($name, $actual) || ($value === null ? $actual[$name] !== null : ($actual[$name] === null || (string) $value !== (string) $actual[$name]))) {
                throw new RuntimeException('Existing history differs from source.');
            }
        }
    }
}
