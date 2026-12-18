<?php
declare(strict_types=1);

namespace SmsApp\Tests\Fakes;

use PDO;
use RuntimeException;
use SmsApp\Messaging\CanonicalHistoryInventory;
use SmsApp\Messaging\CanonicalHistoryPlan;
use SmsApp\Messaging\CanonicalHistoryResolver;
use Throwable;

/** Fixture-only experiment. Never call this against production data. */
final class CanonicalHistoryPrototype
{
    public function __construct(private readonly PDO $pdo) {}

    /** Copy only unsupported-dependency-free fixtures; rejects drift instead of merging. */
    public function copy(): void
    {
        if ($this->pdo->inTransaction() || (int) $this->pdo->query('PRAGMA foreign_keys')->fetchColumn() !== 1) {
            throw new RuntimeException('An independent transaction with foreign keys enabled is required.');
        }
        $this->pdo->beginTransaction();
        try {
            $inventory = (new CanonicalHistoryInventory($this->pdo))->inspect();
            if ($inventory['session_rows'] !== $inventory['resolved']) {
                throw new RuntimeException('Unresolved session.');
            }
            $sessions = $this->pdo->query('SELECT s.*, i.id AS prototype_identity_id FROM sessions_cache s JOIN user_ns_links l ON l.user_id=s.owner_user_id AND l.ns_domain=s.ns_domain JOIN provider_identities i ON i.ns_user=l.ns_user AND i.ns_domain=l.ns_domain ORDER BY s.id');
            $resolver = new CanonicalHistoryResolver($this->pdo);
            while ($row = $sessions->fetch(PDO::FETCH_ASSOC)) {
                $identity = (int) $row['prototype_identity_id'];
                $owner = (int) $row['owner_user_id'];
                $session = (string) $row['session_id'];
                $resolved = $resolver->resolve($identity, $session);
                if ($resolved['status'] !== 'resolved' || $resolved['owner_user_id'] !== $owner) {
                    throw new RuntimeException('Ambiguous session.');
                }
                $plan = (new CanonicalHistoryPlan($this->pdo))->inspect($identity, $session);
                foreach (['scheduled_reply_jobs', 'campaign_message_references'] as $unsupported) {
                    if ($plan['counts'][$unsupported] !== 0) {
                        throw new RuntimeException('Fixture has unsupported linked records.');
                    }
                }
                $folder = $this->pdo->prepare('SELECT f.folder_key, f.name, f.is_system FROM session_folder sf JOIN folders f ON f.id=sf.folder_id AND f.owner_user_id=sf.owner_user_id WHERE sf.owner_user_id=:owner AND sf.session_id=:session');
                $folder->execute([':owner'=>$owner, ':session'=>$session]);
                $folderRow = $folder->fetch(PDO::FETCH_ASSOC);
                unset($row['prototype_identity_id'], $row['owner_user_id'], $row['id']);
                $snapshot = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                $folderSnapshot = is_array($folderRow) ? json_encode($folderRow, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null;
                $find = $this->pdo->prepare('SELECT * FROM prototype_conversations WHERE identity_id=:identity AND provider_session_id=:session');
                $find->execute([':identity'=>$identity, ':session'=>$session]);
                $existing = $find->fetch(PDO::FETCH_ASSOC);
                if (is_array($existing)) {
                    if ((int) $existing['sms_number_id'] !== $resolved['sms_number_id'] || $existing['session_snapshot'] !== $snapshot || $existing['folder_snapshot'] !== $folderSnapshot) {
                        throw new RuntimeException('Conversation drift requires an explicit migration strategy.');
                    }
                    $targetId = (int) $existing['id'];
                } else {
                    $insert = $this->pdo->prepare('INSERT INTO prototype_conversations (identity_id,sms_number_id,provider_session_id,session_snapshot,folder_snapshot) VALUES (:identity,:number,:session,:snapshot,:folder)');
                    $insert->execute([':identity'=>$identity, ':number'=>$resolved['sms_number_id'], ':session'=>$session, ':snapshot'=>$snapshot, ':folder'=>$folderSnapshot]);
                    $targetId = (int) $this->pdo->lastInsertId();
                }
                $messages = $this->pdo->prepare('SELECT * FROM messages WHERE owner_user_id=:owner AND session_id=:session ORDER BY id');
                $messages->execute([':owner'=>$owner, ':session'=>$session]);
                while ($message = $messages->fetch(PDO::FETCH_ASSOC)) {
                    $legacyMessageId = (int) $message['id'];
                    $messageId = (string) $message['ns_message_id'];
                    unset($message['id'], $message['owner_user_id'], $message['session_id']);
                    $payload = json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                    $match = $this->pdo->prepare('SELECT id,conversation_id,message_snapshot FROM prototype_messages WHERE provider_message_id=:provider');
                    $match->execute([':provider'=>$messageId]);
                    $existingMessage = $match->fetch(PDO::FETCH_ASSOC);
                    if (is_array($existingMessage)) {
                        if ((int) $existingMessage['conversation_id'] !== $targetId || $existingMessage['message_snapshot'] !== $payload) {
                            throw new RuntimeException('Message collision or drift.');
                        }
                        $targetMessageId = (int) $existingMessage['id'];
                    } else {
                        $insert = $this->pdo->prepare('INSERT INTO prototype_messages (conversation_id,provider_message_id,message_snapshot) VALUES (:conversation,:provider,:snapshot)');
                        $insert->execute([':conversation'=>$targetId, ':provider'=>$messageId, ':snapshot'=>$payload]);
                        $targetMessageId = (int) $this->pdo->lastInsertId();
                    }
                    $this->copyMediaLinks($owner, $legacyMessageId, $targetMessageId);
                    $this->copyNotificationSnapshots($legacyMessageId, $targetMessageId);
                }
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }
    /** Fixture metadata only; this does not copy, validate, or authorize private files. */
    private function copyMediaLinks(int $owner, int $legacyMessageId, int $targetMessageId): void
    {
        $query = $this->pdo->prepare(
            "SELECT a.*, 'direct' AS prototype_kind, NULL AS prototype_linked_at FROM media a
             WHERE a.owner_user_id=:owner AND a.message_id=:message
             UNION ALL
             SELECT a.*, 'linked' AS prototype_kind, mm.created_at AS prototype_linked_at FROM message_media mm
             JOIN media a ON a.id=mm.media_id AND a.owner_user_id=mm.owner_user_id
             WHERE mm.owner_user_id=:owner AND mm.message_id=:message"
        );
        $query->execute([':owner'=>$owner, ':message'=>$legacyMessageId]);
        while ($media = $query->fetch(PDO::FETCH_ASSOC)) {
            $legacyMediaId = (int) $media['id'];
            $kind = (string) $media['prototype_kind'];
            $linkedAt = $media['prototype_linked_at'];
            unset($media['id'], $media['owner_user_id'], $media['message_id'], $media['prototype_kind'], $media['prototype_linked_at']);
            $snapshot = json_encode($media, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $find = $this->pdo->prepare('SELECT id,media_snapshot FROM prototype_media WHERE legacy_media_id=:id');
            $find->execute([':id'=>$legacyMediaId]);
            $existing = $find->fetch(PDO::FETCH_ASSOC);
            if (is_array($existing)) {
                if ($existing['media_snapshot'] !== $snapshot) throw new RuntimeException('Media metadata drift.');
                $targetMediaId = (int) $existing['id'];
            } else {
                $insert = $this->pdo->prepare('INSERT INTO prototype_media (legacy_media_id,media_snapshot) VALUES (:id,:snapshot)');
                $insert->execute([':id'=>$legacyMediaId, ':snapshot'=>$snapshot]);
                $targetMediaId = (int) $this->pdo->lastInsertId();
            }
            $link = $this->pdo->prepare('SELECT linked_at FROM prototype_media_links WHERE media_id=:media AND message_id=:message AND link_kind=:kind');
            $link->execute([':media'=>$targetMediaId, ':message'=>$targetMessageId, ':kind'=>$kind]);
            $existingLink = $link->fetch(PDO::FETCH_ASSOC);
            if (is_array($existingLink)) {
                if ($existingLink['linked_at'] !== $linkedAt) throw new RuntimeException('Media link drift.');
            } else {
                $insert = $this->pdo->prepare('INSERT INTO prototype_media_links (media_id,message_id,link_kind,linked_at) VALUES (:media,:message,:kind,:linked_at)');
                $insert->execute([':media'=>$targetMediaId, ':message'=>$targetMessageId, ':kind'=>$kind, ':linked_at'=>$linkedAt]);
            }
        }
    }

    /** Fixture snapshot only. This table cannot be processed by the SMTP worker. */
    private function copyNotificationSnapshots(int $legacyMessageId, int $targetMessageId): void
    {
        $query = $this->pdo->prepare('SELECT * FROM smtp_notifications WHERE message_id=:message ORDER BY id');
        $query->execute([':message'=>$legacyMessageId]);
        while ($notification = $query->fetch(PDO::FETCH_ASSOC)) {
            $legacyId = (int) $notification['id'];
            $recipient = (int) $notification['owner_user_id'];
            unset($notification['id'], $notification['owner_user_id'], $notification['message_id']);
            $snapshot = json_encode($notification, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $find = $this->pdo->prepare('SELECT recipient_user_id,message_id,notification_snapshot FROM prototype_notifications WHERE legacy_notification_id=:id');
            $find->execute([':id'=>$legacyId]);
            $existing = $find->fetch(PDO::FETCH_ASSOC);
            if (is_array($existing)) {
                if ((int) $existing['recipient_user_id'] !== $recipient || (int) $existing['message_id'] !== $targetMessageId || $existing['notification_snapshot'] !== $snapshot) {
                    throw new RuntimeException('Notification state drift.');
                }
                continue;
            }
            $insert = $this->pdo->prepare('INSERT INTO prototype_notifications (legacy_notification_id,recipient_user_id,message_id,notification_snapshot) VALUES (:id,:recipient,:message,:snapshot)');
            $insert->execute([':id'=>$legacyId, ':recipient'=>$recipient, ':message'=>$targetMessageId, ':snapshot'=>$snapshot]);
        }
    }

}
