<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use RuntimeException;
use SmsApp\Support\HttpException;

/**
 * Non-routed sync target check; not a user authorization check or sync writer.
 * Must run in the same transaction as any future provider-event write. Existing
 * routes remain owner-scoped. New-session creation, payload validation,
 * timestamps, retries and event deduplication still need implementation.
 */
final class SharedSyncGuard
{
    public function __construct(private readonly PDO $pdo) {}

    /** @return array{conversation_id:int,sms_number_id:int}|null */
    public function conversation(int $identityId, string $sessionId, string $providerNumber): ?array
    {
        $this->requireTransaction();
        if ($identityId < 1 || $sessionId === '' || strlen($sessionId) > 255) return null;
        $key = self::numberKey($providerNumber);
        if ($key === null) return null;
        $query = $this->pdo->prepare('SELECT c.id,c.sms_number_id,c.smsani,n.ns_number,i.ns_user,i.ns_domain
            FROM shared_conversations c JOIN provider_identities i ON i.id=c.identity_id
            JOIN sms_numbers n ON n.id=c.sms_number_id
            WHERE c.identity_id=:identity AND c.provider_session_id=:session AND c.ns_domain=i.ns_domain
              AND n.ns_domain=i.ns_domain AND n.owner_ns_user=i.ns_user');
        $query->execute([':identity'=>$identityId, ':session'=>$sessionId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || self::numberKey((string) $row['smsani']) !== $key || self::numberKey((string) $row['ns_number']) !== $key) return null;
        $numbers = $this->pdo->prepare('SELECT id,ns_number FROM sms_numbers WHERE owner_ns_user=:user AND ns_domain=:domain');
        $numbers->execute([':user'=>$row['ns_user'], ':domain'=>$row['ns_domain']]);
        $matches = 0;
        while ($number = $numbers->fetch(PDO::FETCH_ASSOC)) if (self::numberKey((string) $number['ns_number']) === $key) $matches++;
        if ($matches !== 1) return null;
        return ['conversation_id'=>(int) $row['id'], 'sms_number_id'=>(int) $row['sms_number_id']];
    }

    /** @return array{conversation_id:int,sms_number_id:int,message_id:?int}|null */
    public function message(int $identityId, string $sessionId, string $providerNumber, string $providerMessageId): ?array
    {
        $this->requireTransaction();
        if ($providerMessageId === '' || strlen($providerMessageId) > 255) return null;
        $conversation = $this->conversation($identityId, $sessionId, $providerNumber);
        if ($conversation === null) return null;
        $query = $this->pdo->prepare('SELECT id,conversation_id,legacy_message_id FROM shared_messages WHERE ns_message_id=:id');
        $query->execute([':id'=>$providerMessageId]);
        $existing = $query->fetch(PDO::FETCH_ASSOC);
        if (is_array($existing) && (int) $existing['conversation_id'] !== $conversation['conversation_id']) return null;
        $query = $this->pdo->prepare('SELECT m.id,m.session_id,s.ns_domain,l.ns_user,l.ns_domain AS link_domain
            FROM messages m LEFT JOIN sessions_cache s ON s.owner_user_id=m.owner_user_id AND s.session_id=m.session_id
            LEFT JOIN user_ns_links l ON l.user_id=m.owner_user_id WHERE m.ns_message_id=:id');
        $query->execute([':id'=>$providerMessageId]);
        $legacy = $query->fetch(PDO::FETCH_ASSOC);
        if (is_array($legacy)) {
            // A legacy row is not evidence of a completed migration. Only the
            // exact mapped row in this exact identity/session is safe to reuse.
            if (!is_array($existing) || $existing['legacy_message_id'] === null || (int) $existing['legacy_message_id'] !== (int) $legacy['id']
                || $legacy['session_id'] !== $sessionId || $legacy['ns_user'] === null) return null;
            $identity = $this->pdo->prepare('SELECT 1 FROM provider_identities WHERE id=:id AND ns_user=:user AND ns_domain=:domain');
            $identity->execute([':id'=>$identityId, ':user'=>$legacy['ns_user'], ':domain'=>$legacy['link_domain']]);
            if ($legacy['ns_domain'] !== $legacy['link_domain'] || $identity->fetchColumn() === false) return null;
        } elseif (is_array($existing) && $existing['legacy_message_id'] !== null) {
            // Until cutover defines source-retention semantics, fail closed if a
            // previously mapped legacy message unexpectedly disappears.
            return null;
        }
        return $conversation + ['message_id'=>is_array($existing) ? (int) $existing['id'] : null];
    }

    private function requireTransaction(): void
    {
        if (!$this->pdo->inTransaction() || (int) $this->pdo->query('PRAGMA foreign_keys')->fetchColumn() !== 1) {
            throw new RuntimeException('Sync target checks require an active transaction and enabled foreign keys.');
        }
    }

    private static function numberKey(string $value): ?string
    {
        try { $number = PhoneNumber::normalize($value); } catch (HttpException) { return null; }
        return strlen($number) === 11 && str_starts_with($number, '1') ? substr($number, 1) : $number;
    }
}
