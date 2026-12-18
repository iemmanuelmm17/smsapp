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
            if (count($versions) !== 23 || end($versions) !== '023_shared_scheduled_archive.sql') {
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
            $this->archiveScheduled($owner, $sessionId, $conversationId);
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
            "SELECT 1 FROM auto_reply_events e JOIN messages m ON m.id=e.message_id WHERE e.owner_user_id<>m.owner_user_id AND m.id IN ($messageIds) LIMIT 1",
            "SELECT 1 FROM smtp_notifications n JOIN messages m ON m.id=n.message_id WHERE n.owner_user_id<>m.owner_user_id AND m.id IN ($messageIds) LIMIT 1",
            "SELECT 1 FROM campaign_recipients WHERE message_id IN ($messageIds) LIMIT 1",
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

    /** Snapshot legacy jobs and references only; no worker uses these records. */
    private function archiveScheduled(int $owner, string $sessionId, int $conversationId): void
    {
        $messageIds = 'SELECT id FROM messages WHERE owner_user_id=:owner AND session_id=:session';
        $query = $this->pdo->prepare("SELECT j.* FROM scheduled_messages j WHERE (j.owner_user_id=:owner AND j.session_id=:session)
            OR j.source_message_id IN ($messageIds) OR j.message_id IN ($messageIds)
            OR j.id IN (SELECT e.scheduled_message_id FROM auto_reply_events e WHERE e.scheduled_message_id IS NOT NULL AND e.message_id IN ($messageIds)) ORDER BY j.id");
        $query->execute([':owner'=>$owner, ':session'=>$sessionId]);
        $findJob = $this->pdo->prepare('SELECT * FROM shared_scheduled_archive WHERE legacy_job_id=:job');
        $findShared = $this->pdo->prepare('SELECT sm.id FROM shared_messages sm JOIN shared_conversations c ON c.id=sm.conversation_id WHERE sm.legacy_message_id=:message AND c.id=:conversation');
        $ownerForMessage = $this->pdo->prepare('SELECT owner_user_id FROM messages WHERE id=:id');
        $findSessionLink = $this->pdo->prepare('SELECT 1 FROM shared_scheduled_conversation_links WHERE legacy_job_id=:job AND shared_conversation_id=:conversation');
        $insertSessionLink = $this->pdo->prepare('INSERT INTO shared_scheduled_conversation_links (legacy_job_id,shared_conversation_id) VALUES (:job,:conversation)');
        $findLink = $this->pdo->prepare('SELECT legacy_event_id FROM shared_scheduled_message_links WHERE legacy_job_id=:job AND shared_message_id=:message AND relation=:relation');
        $insertLink = $this->pdo->prepare('INSERT INTO shared_scheduled_message_links (legacy_job_id,shared_message_id,relation,legacy_event_id) VALUES (:job,:message,:relation,:event)');
        $expectedSessionLinks = 0; $expectedMessageLinks = 0;
        while ($job = $query->fetch(PDO::FETCH_ASSOC)) {
            if ((int) $job['owner_user_id'] !== $owner) throw new RuntimeException('Scheduled job ownership mismatch.');
            $jobId = (int) $job['id'];
            foreach (['source_message_id','message_id'] as $field) {
                if ($job[$field] !== null) {
                    $ownerForMessage->execute([':id'=>$job[$field]]);
                    $actual = $ownerForMessage->fetchColumn();
                    if ($actual === false || (int) $actual !== $owner) throw new RuntimeException('Scheduled message ownership mismatch.');
                }
            }
            $values = ['legacy_job_id'=>$jobId, 'legacy_owner_user_id'=>$owner,
                'snapshot_json'=>json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
            $findJob->execute([':job'=>$jobId]); $existing = $findJob->fetch(PDO::FETCH_ASSOC);
            if (is_array($existing)) $this->assertSame($values, $existing);
            else $this->insert('shared_scheduled_archive', $values);
            if ($job['session_id'] !== null && $job['session_id'] === $sessionId) {
                $parameters = [':job'=>$jobId, ':conversation'=>$conversationId];
                $findSessionLink->execute($parameters);
                if ($findSessionLink->fetchColumn() === false) $insertSessionLink->execute($parameters);
                $expectedSessionLinks++;
            }
            $references = [];
            foreach (['source_message_id'=>'source','message_id'=>'sent'] as $field=>$relation) {
                if ($job[$field] !== null) $references[] = [(int) $job[$field], $relation, null];
            }
            $events = $this->pdo->prepare("SELECT e.id,e.owner_user_id,e.message_id FROM auto_reply_events e WHERE e.scheduled_message_id=:job AND e.message_id IN ($messageIds)");
            $events->execute([':job'=>$jobId, ':owner'=>$owner, ':session'=>$sessionId]);
            while ($event = $events->fetch(PDO::FETCH_ASSOC)) {
                if ((int) $event['owner_user_id'] !== $owner) throw new RuntimeException('Automation ownership mismatch.');
                $references[] = [(int) $event['message_id'], 'automation', (int) $event['id']];
            }
            foreach ($references as [$legacyMessage, $relation, $eventId]) {
                $findShared->execute([':message'=>$legacyMessage, ':conversation'=>$conversationId]);
                $sharedId = $findShared->fetchColumn();
                if ($sharedId === false) continue; // another conversation is archived separately
                $parameters = [':job'=>$jobId, ':message'=>(int) $sharedId, ':relation'=>$relation];
                $findLink->execute($parameters); $link = $findLink->fetch(PDO::FETCH_ASSOC);
                if (is_array($link)) {
                    if (($link['legacy_event_id'] === null ? null : (int) $link['legacy_event_id']) !== $eventId) throw new RuntimeException('Scheduled reference changed.');
                } else $insertLink->execute($parameters + [':event'=>$eventId]);
                $expectedMessageLinks++;
            }
        }
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM shared_scheduled_conversation_links WHERE shared_conversation_id=:id');
        $count->execute([':id'=>$conversationId]);
        if ((int) $count->fetchColumn() !== $expectedSessionLinks) throw new RuntimeException('Unexpected scheduled conversation links.');
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM shared_scheduled_message_links l JOIN shared_messages m ON m.id=l.shared_message_id WHERE m.conversation_id=:id');
        $count->execute([':id'=>$conversationId]);
        if ((int) $count->fetchColumn() !== $expectedMessageLinks) throw new RuntimeException('Unexpected scheduled message links.');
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
