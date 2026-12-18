<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use Closure;
use PDO;
use SmsApp\Support\HttpException;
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
            'from_user_field_absent','from_user_field_nonempty','from_user_field_empty_or_nontext',
            'effective_from_number_nonempty','effective_from_number_empty',
            'empty_from_fallback_phone_like','empty_from_fallback_non_phone','empty_from_fallback_empty',
            'selected_to_terminating','selected_to_dialed','selected_to_number','selected_to_empty',
            'from_alias_masked_nonempty','to_alias_masked_nonempty','timestamp_alias_masked_nonempty','status_alias_masked_nonempty',
            'explicit_inbound_direction','explicit_outbound_direction','direction_missing_or_other',
        ], 0);
        // Each explicit-direction dialed event gets one mutually exclusive
        // comparison outcome. Cache values are observations, never authority.
        foreach (['inbound','outbound'] as $direction) {
            foreach (['no_owner_or_session','session_not_found','invalid_dialed','invalid_cached_numbers',
                'matches_local_only','matches_remote_only','matches_both','matches_neither'] as $outcome) {
                $counts['dialed_' . $direction . '_' . $outcome] = 0;
            }
        }
        $sessionLookup = $this->pdo->prepare('SELECT smsani, remote FROM sessions_cache WHERE owner_user_id = :owner AND session_id = :session');
        $query = $this->pdo->query(
            "SELECT CASE WHEN length(CAST(payload_ciphertext AS BLOB)) <= " . self::MAX_CIPHER_BYTES . "
                THEN payload_ciphertext ELSE NULL END AS safe_ciphertext, owner_user_id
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
            // Match the processor's *first scalar*, including an empty first
            // value that prevents later aliases being selected. No values leave
            // this process and a phone-like string may still be an identity.
            $fromAliases = ['from-number','from_number'];
            $toAliases = ['terminating-number','terminating_number','dialed','to-number','to_number'];
            $from = self::selectedText($event, $fromAliases, 255);
            $fromUserAliases = ['from-user-id','from_user_id'];
            $fromUser = self::selectedText($event, $fromUserAliases, 512);
            $counts['from_user_field_' . self::fieldState($event, $fromUserAliases)]++;
            if ($from !== '') $counts['effective_from_number_nonempty']++;
            else {
                $counts['effective_from_number_empty']++;
                if ($fromUser === '') $counts['empty_from_fallback_empty']++;
                else {
                    try { PhoneNumber::normalize($fromUser); $counts['empty_from_fallback_phone_like']++; }
                    catch (HttpException) { $counts['empty_from_fallback_non_phone']++; }
                }
            }
            $toKey = self::selectedKey($event, $toAliases);
            $toValue = $toKey === null ? '' : trim((string) $event[$toKey]);
            if ($toValue === '') $counts['selected_to_empty']++;
            elseif (in_array($toKey, ['terminating-number','terminating_number'], true)) $counts['selected_to_terminating']++;
            elseif ($toKey === 'dialed') $counts['selected_to_dialed']++;
            else $counts['selected_to_number']++;
            foreach ([
                'from_alias_masked_nonempty' => $fromAliases,
                'to_alias_masked_nonempty' => $toAliases,
                'timestamp_alias_masked_nonempty' => ['timestamp','message-timestamp','occurred_at'],
                'status_alias_masked_nonempty' => ['status','message-status','message_status','delivery-status','delivery_status'],
            ] as $name => $aliases) {
                if (self::masksLaterValue($event, $aliases)) $counts[$name]++;
            }
            $direction = strtolower(self::selectedText($event, ['direction'], 32));
            if (in_array($direction, ['in','inbound','term','terminating','received'], true)) $counts['explicit_inbound_direction']++;
            elseif (in_array($direction, ['out','outbound','orig','originating','sent'], true)) $counts['explicit_outbound_direction']++;
            else $counts['direction_missing_or_other']++;
            if ($toKey === 'dialed' && ($direction === 'in' || in_array($direction, ['inbound','term','terminating','received'], true))) {
                $outcome = self::compareDialed($event, $row['owner_user_id'], $toValue, $sessionLookup);
                $counts['dialed_inbound_' . $outcome]++;
            } elseif ($toKey === 'dialed' && in_array($direction, ['out','outbound','orig','originating','sent'], true)) {
                $outcome = self::compareDialed($event, $row['owner_user_id'], $toValue, $sessionLookup);
                $counts['dialed_outbound_' . $outcome]++;
            }
            // Only fixed candidate key names are counted. Presence does not
            // establish their semantics, validity, monotonicity or provenance.
            if (self::hasAnyKey($event, ['revision','version','message-revision','message_revision'])) $counts['candidate_revision_key_present']++;
            if (self::hasAnyKey($event, ['updated-at','updated_at','update-timestamp','update_timestamp','event-timestamp','event_timestamp'])) $counts['candidate_update_time_key_present']++;
            unset($event, $decoded, $plaintext);
        }
        return $counts;
    }

    /** @param array<string,mixed> $event */
    private static function compareDialed(array $event, mixed $owner, string $dialed, \PDOStatement $lookup): string
    {
        // Use exactly the message parser's session aliases and truncation.
        $session = self::selectedText($event, ['messagesession-id','messagesession_id','session-id','session_id'], 255);
        if (!is_numeric($owner) || (int) $owner < 1 || $session === '') return 'no_owner_or_session';
        $lookup->execute([':owner' => (int) $owner, ':session' => $session]);
        $cached = $lookup->fetch(PDO::FETCH_ASSOC);
        if (!is_array($cached)) return 'session_not_found';
        try { $number = PhoneNumber::normalize(substr($dialed, 0, 255)); }
        catch (HttpException) { return 'invalid_dialed'; }
        try {
            $local = PhoneNumber::normalize((string) $cached['smsani']);
            $remote = PhoneNumber::normalize((string) $cached['remote']);
        } catch (HttpException) { return 'invalid_cached_numbers'; }
        $matchesLocal = $number === $local;
        $matchesRemote = $number === $remote;
        if ($matchesLocal && $matchesRemote) return 'matches_both';
        if ($matchesLocal) return 'matches_local_only';
        if ($matchesRemote) return 'matches_remote_only';
        return 'matches_neither';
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

    /** @param array<string,mixed> $event @param list<string> $aliases */
    private static function selectedKey(array $event, array $aliases): ?string
    {
        foreach ($aliases as $alias) if (array_key_exists($alias, $event) && is_scalar($event[$alias])) return $alias;
        return null;
    }

    /** @param array<string,mixed> $event @param list<string> $aliases */
    private static function selectedText(array $event, array $aliases, int $maximum): string
    {
        $key = self::selectedKey($event, $aliases);
        return $key === null ? '' : substr(trim((string) $event[$key]), 0, $maximum);
    }

    /** @param array<string,mixed> $event @param list<string> $aliases */
    private static function masksLaterValue(array $event, array $aliases): bool
    {
        $selected = self::selectedKey($event, $aliases);
        if ($selected === null || trim((string) $event[$selected]) !== '') return false;
        $after = false;
        foreach ($aliases as $alias) {
            if ($alias === $selected) { $after = true; continue; }
            if ($after && array_key_exists($alias, $event) && is_scalar($event[$alias]) && trim((string) $event[$alias]) !== '') return true;
        }
        return false;
    }

    /** @param array<string,mixed> $event @param list<string> $keys */
    private static function hasAnyKey(array $event, array $keys): bool
    {
        foreach ($keys as $key) if (array_key_exists($key, $event)) return true;
        return false;
    }
}
