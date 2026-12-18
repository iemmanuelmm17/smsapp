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
                foreach (['direct_media_links', 'message_media_links', 'smtp_notifications', 'scheduled_reply_jobs', 'campaign_message_references'] as $unsupported) {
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
                    $messageId = (string) $message['ns_message_id'];
                    unset($message['id'], $message['owner_user_id'], $message['session_id']);
                    $payload = json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                    $match = $this->pdo->prepare('SELECT conversation_id,message_snapshot FROM prototype_messages WHERE provider_message_id=:provider');
                    $match->execute([':provider'=>$messageId]);
                    $existingMessage = $match->fetch(PDO::FETCH_ASSOC);
                    if (is_array($existingMessage)) {
                        if ((int) $existingMessage['conversation_id'] !== $targetId || $existingMessage['message_snapshot'] !== $payload) {
                            throw new RuntimeException('Message collision or drift.');
                        }
                        continue;
                    }
                    $insert = $this->pdo->prepare('INSERT INTO prototype_messages (conversation_id,provider_message_id,message_snapshot) VALUES (:conversation,:provider,:snapshot)');
                    $insert->execute([':conversation'=>$targetId, ':provider'=>$messageId, ':snapshot'=>$payload]);
                }
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }
}
