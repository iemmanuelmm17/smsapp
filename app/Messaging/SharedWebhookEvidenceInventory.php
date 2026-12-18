<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use Closure;
use PDO;
use Throwable;

/**
 * Aggregate metadata from retained encrypted message webhooks. Not sync,
 * migration, provider documentation, or an authorization decision. Caller
 * owns a read transaction and supplies the application's decrypt operation.
 */
final class SharedWebhookEvidenceInventory
{
    private const MAX_EVENTS = 10000;
    private const MAX_CIPHER_BYTES = 1500000;
    private const MAX_PLAINTEXT_BYTES = 1048576;
    private readonly Closure $decrypt;

    /** @param callable(string):string $decrypt */
    public function __construct(private readonly PDO $pdo, callable $decrypt)
    {
        $this->decrypt = Closure::fromCallable($decrypt);
    }

    /** @return array<string,int> Only fixed aggregate keys; no payload content or identifiers. */
    public function inspect(): array
    {
        $counts = array_fill_keys([
            'scanned_message_events','older_events_not_scanned','ciphertext_oversized','decrypt_failed',
            'plaintext_oversized','invalid_payload','valid_message_payloads',
            'from_field_absent','from_field_nonempty','from_field_empty_or_nontext',
            'to_field_absent','to_field_nonempty','to_field_empty_or_nontext',
            'timestamp_field_absent','timestamp_field_nonempty','timestamp_field_empty_or_nontext',
            'status_field_absent','status_field_nonempty','status_field_empty_or_nontext',
            'candidate_revision_key_present','candidate_update_time_key_present',
        ], 0);
        $query = $this->pdo->query(
            "SELECT CASE WHEN length(CAST(payload_ciphertext AS BLOB)) <= " . self::MAX_CIPHER_BYTES . "
                THEN payload_ciphertext ELSE NULL END AS safe_ciphertext
             FROM webhook_events WHERE model='message' ORDER BY id DESC LIMIT " . (self::MAX_EVENTS + 1)
        );
        while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
            if ($counts['scanned_message_events'] === self::MAX_EVENTS) {
                $counts['older_events_not_scanned'] = 1;
                break;
            }
            $counts['scanned_message_events']++;
            if (!is_string($row['safe_ciphertext'])) { $counts['ciphertext_oversized']++; continue; }
            try { $plaintext = ($this->decrypt)($row['safe_ciphertext']); }
            catch (Throwable) { $counts['decrypt_failed']++; continue; }
            if (!is_string($plaintext) || strlen($plaintext) > self::MAX_PLAINTEXT_BYTES) {
                $counts['plaintext_oversized']++; continue;
            }
            try { $decoded = json_decode($plaintext, false, 64, JSON_THROW_ON_ERROR); }
            catch (Throwable) { $counts['invalid_payload']++; continue; }
            if (!is_object($decoded)) { $counts['invalid_payload']++; continue; }
            $event = get_object_vars($decoded);
            $counts['valid_message_payloads']++;
            foreach ([
                'from_field' => ['from-number','from_number'],
                'to_field' => ['terminating-number','terminating_number','dialed','to-number','to_number'],
                'timestamp_field' => ['timestamp','message-timestamp','occurred_at'],
                'status_field' => ['status','message-status','message_status','delivery-status','delivery_status'],
            ] as $field => $aliases) {
                $counts[$field . '_' . self::fieldState($event, $aliases)]++;
            }
            // Only fixed candidate key names are counted. Presence does not
            // establish their semantics, validity, monotonicity or provenance.
            if (self::hasAnyKey($event, ['revision','version','message-revision','message_revision'])) $counts['candidate_revision_key_present']++;
            if (self::hasAnyKey($event, ['updated-at','updated_at','update-timestamp','update_timestamp','event-timestamp','event_timestamp'])) $counts['candidate_update_time_key_present']++;
            unset($event, $decoded, $plaintext);
        }
        return $counts;
    }

    /** @param array<string,mixed> $event @param list<string> $aliases */
    private static function fieldState(array $event, array $aliases): string
    {
        $present = false;
        foreach ($aliases as $alias) {
            if (!array_key_exists($alias, $event)) continue;
            $present = true;
            $value = $event[$alias];
            if ((is_string($value) || is_int($value) || is_float($value)) && trim((string) $value) !== '') return 'nonempty';
        }
        return $present ? 'empty_or_nontext' : 'absent';
    }

    /** @param array<string,mixed> $event @param list<string> $keys */
    private static function hasAnyKey(array $event, array $keys): bool
    {
        foreach ($keys as $key) if (array_key_exists($key, $event)) return true;
        return false;
    }
}
