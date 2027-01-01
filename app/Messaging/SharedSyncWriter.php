<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use SmsApp\Support\HttpException;
use Throwable;

/**
 * Non-routed, fixture-only writer for normalized SMS snapshots in an existing
 * shared conversation. No webhook/reconciliation path calls this. It does not
 * create sessions, import MMS, fan out notifications, run automation or check
 * user access. Never use for production sync before cutover is complete.
 */
final class SharedSyncWriter
{
    public function __construct(private readonly PDO $pdo) {}

    /**
     * Fully normalized snapshot; timestamps must be UTC second-resolution ISO.
     * observed_at must be a stable provider ordering timestamp, not local receipt time;
     * integrations without reliable ordering must not use this writer.
     * @param array{message_id:string,direction:string,type:string,text:string,from_num:string,to_num:string,status:string,status_raw:string,occurred_at:string,observed_at:string} $event
     * @return 'inserted'|'updated'|'duplicate'|'stale'
     */
    public function applyMessage(int $identityId, string $sessionId, string $providerNumber, array $event): string
    {
        if ($this->pdo->inTransaction() || (int) $this->pdo->query('PRAGMA foreign_keys')->fetchColumn() !== 1) {
            throw new RuntimeException('Sync requires its own transaction and enabled foreign keys.');
        }
        foreach (['message_id','direction','type','text','from_num','to_num','status','status_raw','occurred_at','observed_at'] as $field) {
            if (!isset($event[$field]) || !is_string($event[$field])) throw new RuntimeException('A complete normalized snapshot is required.');
        }
        if ($event['message_id'] === '' || strlen($event['message_id']) > 255
            || !in_array($event['direction'], ['inbound','outbound'], true) || $event['type'] !== 'sms'
            || strlen($event['text']) > 20000 || strlen($event['from_num']) > 255 || strlen($event['to_num']) > 255
            || preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $event['status']) !== 1 || strlen($event['status_raw']) > 128
            || self::numberKey($event['from_num']) === null || self::numberKey($event['to_num']) === null
            || !self::sameNumber($providerNumber, $event['direction'] === 'inbound' ? $event['to_num'] : $event['from_num'])
            || self::utcTimestamp($event['occurred_at']) === null || self::utcTimestamp($event['observed_at']) === null) {
            throw new RuntimeException('Invalid normalized SMS snapshot.');
        }
        $this->pdo->beginTransaction();
        try {
            $target = (new SharedSyncGuard($this->pdo))->message($identityId, $sessionId, $providerNumber, $event['message_id']);
            if ($target === null) throw new RuntimeException('Sync target is unavailable or conflicts with existing history.');
            $existing = null;
            if ($target['message_id'] !== null) {
                $query = $this->pdo->prepare('SELECT * FROM shared_messages WHERE id=:id AND conversation_id=:conversation');
                $query->execute([':id'=>$target['message_id'], ':conversation'=>$target['conversation_id']]);
                $existing = $query->fetch(PDO::FETCH_ASSOC);
                if (!is_array($existing)) throw new RuntimeException('Sync target changed.');
            }
            $fields = ['direction','type','text','from_num','to_num','status','status_raw'];
            if (is_array($existing)) {
                // Deletion provenance and restoration semantics are unresolved.
                // Refuse all snapshots for a tombstoned message, including
                // duplicates and stale updates; never mutate hidden history.
                if ($existing['deleted_at'] !== null) throw new RuntimeException('Deleted message reconciliation is not supported.');
                // Backfill preserves a legacy receipt-time status_updated_at,
                // which is not a provider ordering timestamp. Never compare it.
                if ($existing['legacy_message_id'] !== null) throw new RuntimeException('Legacy message ordering provenance is unknown.');
                if ($existing['direction'] !== $event['direction'] || $existing['type'] !== 'sms'
                    || !self::sameNumber((string) $existing['from_num'], $event['from_num'])
                    || !self::sameNumber((string) $existing['to_num'], $event['to_num'])
                    || self::utcTimestamp((string) $existing['occurred_at']) !== self::utcTimestamp($event['occurred_at'])) {
                    throw new RuntimeException('Existing message identity conflicts with snapshot.');
                }
                $oldObserved = $existing['status_updated_at'];
                if ($oldObserved === null) throw new RuntimeException('Existing message has no reliable ordering timestamp.');
                if ($oldObserved !== null) {
                    $oldTime = self::utcTimestamp((string) $oldObserved);
                    if ($oldTime === null) throw new RuntimeException('Existing message timestamp is ambiguous.');
                    $newTime = self::utcTimestamp($event['observed_at']);
                    if ($newTime < $oldTime) { $this->pdo->commit(); return 'stale'; }
                    if ($newTime === $oldTime) {
                        foreach ($fields as $field) if ($existing[$field] !== $event[$field]) throw new RuntimeException('Conflicting snapshot at the same timestamp.');
                        $this->pdo->commit(); return 'duplicate';
                    }
                }
                $update = $this->pdo->prepare('UPDATE shared_messages SET text=:text,from_num=:from_num,to_num=:to_num,status=:status,status_raw=:status_raw,status_updated_at=:observed,updated_at=:updated WHERE id=:id AND conversation_id=:conversation');
                $update->execute([':text'=>$event['text'], ':from_num'=>$event['from_num'], ':to_num'=>$event['to_num'], ':status'=>$event['status'], ':status_raw'=>$event['status_raw'], ':observed'=>$event['observed_at'], ':updated'=>$event['observed_at'], ':id'=>$target['message_id'], ':conversation'=>$target['conversation_id']]);
                // Only replace a preview when this is still the latest cached
                // message and the session timestamp points at the same second.
                $preview = $this->pdo->prepare('SELECT c.last_timestamp, (SELECT m.id FROM shared_messages m WHERE m.conversation_id=c.id AND m.deleted_at IS NULL ORDER BY m.occurred_at DESC,m.id DESC LIMIT 1) AS latest_id, (SELECT COUNT(*) FROM shared_messages m WHERE m.conversation_id=c.id AND m.deleted_at IS NULL AND m.occurred_at=c.last_timestamp) AS latest_count FROM shared_conversations c WHERE c.id=:id');
                $preview->execute([':id'=>$target['conversation_id']]);
                $latest = $preview->fetch(PDO::FETCH_ASSOC);
                if (is_array($latest) && (int) $latest['latest_count'] === 1 && (int) $latest['latest_id'] === (int) $target['message_id'] && is_string($latest['last_timestamp'])
                    && self::utcTimestamp($latest['last_timestamp']) === self::utcTimestamp($event['occurred_at'])) {
                    $refresh = $this->pdo->prepare("UPDATE shared_conversations SET last_mesg=:text,last_sender=:sender,last_mesg_type='sms',updated_at=:updated WHERE id=:id");
                    $refresh->execute([':text'=>$event['text'], ':sender'=>$event['from_num'], ':updated'=>$event['observed_at'], ':id'=>$target['conversation_id']]);
                }
                $this->pdo->commit(); return 'updated';
            }
            $insert = $this->pdo->prepare("INSERT INTO shared_messages (conversation_id,ns_message_id,direction,type,status_raw,status,text,from_num,to_num,occurred_at,source,status_updated_at,created_at,updated_at)
                VALUES (:conversation,:id,:direction,'sms',:status_raw,:status,:text,:from_num,:to_num,:occurred,'netsapiens',:observed,:created,:updated)");
            $insert->execute([':conversation'=>$target['conversation_id'], ':id'=>$event['message_id'], ':direction'=>$event['direction'], ':status_raw'=>$event['status_raw'], ':status'=>$event['status'], ':text'=>$event['text'], ':from_num'=>$event['from_num'], ':to_num'=>$event['to_num'], ':occurred'=>$event['occurred_at'], ':observed'=>$event['observed_at'], ':created'=>$event['observed_at'], ':updated'=>$event['observed_at']]);
            $query = $this->pdo->prepare('SELECT last_timestamp FROM shared_conversations WHERE id=:id');
            $query->execute([':id'=>$target['conversation_id']]);
            $last = $query->fetchColumn();
            $lastTime = $last === null ? null : self::utcTimestamp((string) $last);
            if ($last !== null && $lastTime === null) throw new RuntimeException('Existing conversation timestamp is ambiguous.');
            // Second-resolution ties cannot establish which message is latest.
            // Roll back the insert rather than guessing at preview/read state.
            if ($lastTime !== null && self::utcTimestamp($event['occurred_at']) === $lastTime) {
                throw new RuntimeException('Message ordering is ambiguous at the conversation timestamp.');
            }
            if ($lastTime === null || self::utcTimestamp($event['occurred_at']) > $lastTime) {
                $update = $this->pdo->prepare("UPDATE shared_conversations SET last_timestamp=:occurred,last_mesg=:text,last_sender=:sender,last_mesg_type='sms',
                    last_status=CASE WHEN CAST(:is_inbound AS INTEGER)=1 THEN 'unread' ELSE last_status END,
                    local_read_status=CASE WHEN CAST(:reset_read AS INTEGER)=1 THEN NULL ELSE local_read_status END,updated_at=:updated WHERE id=:id");
                $inbound = $event['direction'] === 'inbound' ? 1 : 0;
                $update->execute([':occurred'=>$event['occurred_at'], ':text'=>$event['text'], ':sender'=>$event['from_num'], ':is_inbound'=>$inbound, ':reset_read'=>$inbound, ':updated'=>$event['observed_at'], ':id'=>$target['conversation_id']]);
            }
            $this->pdo->commit(); return 'inserted';
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    private static function sameNumber(string $left, string $right): bool
    {
        $a = self::numberKey($left);
        return $a !== null && $a === self::numberKey($right);
    }

    private static function numberKey(string $value): ?string
    {
        try { $number = PhoneNumber::normalize($value); } catch (HttpException) { return null; }
        return strlen($number) === 11 && str_starts_with($number, '1') ? substr($number, 1) : $number;
    }

    private static function utcTimestamp(string $value): ?int
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d\\TH:i:s\\Z') !== $value) return null;
        return $date->getTimestamp();
    }
}
