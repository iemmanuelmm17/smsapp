<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use SmsApp\Support\HttpException;

/** Aggregate, read-only inspection of legacy rows against fixture-writer constraints.
 * It cannot establish timestamp provenance, provider ordering, or cutover safety.
 */
final class SharedSyncReadiness
{
    public function __construct(private readonly PDO $pdo) {}

    /** @return array<string,int> Counts may overlap; no identifiers or message content. */
    public function inspect(): array
    {
        $result = array_fill_keys([
            'source_sessions','source_messages','invalid_session_timestamps','missing_sessions',
            'unsupported_message_types','invalid_message_ids','invalid_message_timestamps',
            'missing_status_timestamps','invalid_status_timestamps','invalid_statuses',
            'invalid_addresses','local_number_mismatches','oversized_message_texts',
            'tied_timestamp_groups','messages_in_tied_timestamp_groups',
        ], 0);
        foreach (['session_time','message_time'] as $prefix) {
            foreach (['missing','utc_seconds','naive_seconds','offset_seconds','fractional_iso','epoch_digits','other'] as $shape) {
                $result[$prefix . '_shape_' . $shape] = 0;
            }
        }
        foreach (['type_sms_case_insensitive','type_mms_case_insensitive','type_other',
            'from_empty','from_non_phone','from_phone','to_empty','to_non_phone','to_phone',
            'session_local_unusable','message_local_unusable','local_both_valid_equal','local_both_valid_different',
            'opposite_address_matches_local','naive_wall_time_valid_messages','naive_wall_time_invalid_messages',
            'naive_wall_time_tied_groups','naive_wall_time_messages_in_ties'] as $name) $result[$name] = 0;
        foreach (['inbound','outbound'] as $direction) {
            foreach (['messages','from_empty','to_empty','from_matches_local','to_matches_local',
                'from_matches_remote','to_matches_remote','session_remote_unusable'] as $metric) {
                $result[$direction . '_' . $metric] = 0;
            }
        }
        $sessions = $this->pdo->query('SELECT last_timestamp FROM sessions_cache');
        while ($row = $sessions->fetch(PDO::FETCH_ASSOC)) {
            $result['source_sessions']++;
            $result['session_time_shape_' . self::timestampShape($row['last_timestamp'])]++;
            if ($row['last_timestamp'] !== null && !self::timestamp((string) $row['last_timestamp'])) $result['invalid_session_timestamps']++;
        }
        // Ordering allows bounded-memory tie counting without exposing keys or bodies.
        $messages = $this->pdo->query('SELECT m.owner_user_id,m.session_id,m.ns_message_id,m.direction,m.type,m.status,m.status_raw,
            m.from_num,m.to_num,m.occurred_at,m.status_updated_at,length(CAST(m.text AS BLOB)) AS text_bytes,
            s.id AS session_row_id,s.smsani,s.remote FROM messages m LEFT JOIN sessions_cache s
            ON s.owner_user_id=m.owner_user_id AND s.session_id=m.session_id
            ORDER BY m.owner_user_id,m.session_id,m.occurred_at,m.id');
        $lastKey = null; $run = 0;
        $finishRun = static function () use (&$result, &$run): void {
            if ($run > 1) { $result['tied_timestamp_groups']++; $result['messages_in_tied_timestamp_groups'] += $run; }
        };
        while ($row = $messages->fetch(PDO::FETCH_ASSOC)) {
            $result['source_messages']++;
            if ($row['session_row_id'] === null) $result['missing_sessions']++;
            if ($row['type'] !== 'sms') $result['unsupported_message_types']++;
            $type = strtolower(trim((string) $row['type']));
            $result[in_array($type, ['sms','mms'], true) ? 'type_' . $type . '_case_insensitive' : 'type_other']++;
            $result['message_time_shape_' . self::timestampShape($row['occurred_at'])]++;
            if ($row['ns_message_id'] === '' || strlen((string) $row['ns_message_id']) > 255) $result['invalid_message_ids']++;
            $validTime = self::timestamp((string) $row['occurred_at']);
            if (!$validTime) $result['invalid_message_timestamps']++;
            if ($row['status_updated_at'] === null) $result['missing_status_timestamps']++;
            elseif (!self::timestamp((string) $row['status_updated_at'])) $result['invalid_status_timestamps']++;
            if (preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', (string) $row['status']) !== 1 || strlen((string) $row['status_raw']) > 128) $result['invalid_statuses']++;
            $from = self::number((string) $row['from_num']); $to = self::number((string) $row['to_num']);
            foreach (['from'=>$from, 'to'=>$to] as $side=>$number) {
                $raw = (string) $row[$side . '_num'];
                $result[$side . '_' . (trim($raw) === '' ? 'empty' : ($number === null ? 'non_phone' : 'phone'))]++;
            }
            if ($from === null || $to === null || strlen((string) $row['from_num']) > 255 || strlen((string) $row['to_num']) > 255) $result['invalid_addresses']++;
            $local = self::number((string) ($row['smsani'] ?? ''));
            $messageLocal = $row['direction'] === 'inbound' ? $to : ($row['direction'] === 'outbound' ? $from : null);
            if ($local === null || $messageLocal === null || $local !== $messageLocal) $result['local_number_mismatches']++;
            if ($local === null) $result['session_local_unusable']++;
            if ($messageLocal === null) $result['message_local_unusable']++;
            if ($local !== null && $messageLocal !== null) $result[$local === $messageLocal ? 'local_both_valid_equal' : 'local_both_valid_different']++;
            $opposite = $row['direction'] === 'inbound' ? $from : ($row['direction'] === 'outbound' ? $to : null);
            if ($local !== null && $opposite === $local) $result['opposite_address_matches_local']++;
            $direction = (string) $row['direction'];
            if (in_array($direction, ['inbound','outbound'], true)) {
                $result[$direction . '_messages']++;
                if (trim((string) $row['from_num']) === '') $result[$direction . '_from_empty']++;
                if (trim((string) $row['to_num']) === '') $result[$direction . '_to_empty']++;
                if ($local !== null && $from === $local) $result[$direction . '_from_matches_local']++;
                if ($local !== null && $to === $local) $result[$direction . '_to_matches_local']++;
                $remote = self::number((string) ($row['remote'] ?? ''));
                if ($remote === null) $result[$direction . '_session_remote_unusable']++;
                if ($remote !== null && $from === $remote) $result[$direction . '_from_matches_remote']++;
                if ($remote !== null && $to === $remote) $result[$direction . '_to_matches_remote']++;
            }
            if ((int) $row['text_bytes'] > 20000) $result['oversized_message_texts']++;
            $key = $validTime ? [(int) $row['owner_user_id'], (string) $row['session_id'], (string) $row['occurred_at']] : null;
            if ($key !== null && $key === $lastKey) $run++;
            else { $finishRun(); $run = $key === null ? 0 : 1; $lastKey = $key; }
        }
        $finishRun();
        // Separately group valid, timezone-naive wall-clock values. A space and T
        // are equivalent separators here; this never claims the same instant.
        $naive = $this->pdo->query("SELECT owner_user_id,session_id,occurred_at FROM messages
            WHERE length(occurred_at)=19 ORDER BY owner_user_id,session_id,replace(occurred_at,'T',' '),id");
        $lastKey = null; $run = 0;
        $finishNaive = static function () use (&$result, &$run): void {
            if ($run > 1) { $result['naive_wall_time_tied_groups']++; $result['naive_wall_time_messages_in_ties'] += $run; }
        };
        while ($row = $naive->fetch(PDO::FETCH_ASSOC)) {
            $value = (string) $row['occurred_at'];
            if (self::timestampShape($value) !== 'naive_seconds') continue;
            $wall = substr_replace($value, ' ', 10, 1);
            $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $wall, new DateTimeZone('UTC'));
            $valid = $date !== false && $date->format('Y-m-d H:i:s') === $wall;
            if (!$valid) { $result['naive_wall_time_invalid_messages']++; continue; }
            $result['naive_wall_time_valid_messages']++;
            $key = [(int) $row['owner_user_id'], (string) $row['session_id'], $wall];
            if ($key === $lastKey) $run++;
            else { $finishNaive(); $run = 1; $lastKey = $key; }
        }
        $finishNaive();
        return $result;
    }

    private static function number(string $value): ?string
    {
        try { $number = PhoneNumber::normalize($value); } catch (HttpException) { return null; }
        return strlen($number) === 11 && str_starts_with($number, '1') ? substr($number, 1) : $number;
    }

    /** Shape only, not validation, timezone inference or conversion. */
    private static function timestampShape(mixed $value): string
    {
        if ($value === null || $value === '') return 'missing';
        $value = (string) $value;
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $value) === 1) return 'utc_seconds';
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/D', $value) === 1) return 'naive_seconds';
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}[+-]\d{2}:?\d{2}$/D', $value) === 1) return 'offset_seconds';
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}\.\d+(?:Z|[+-]\d{2}:?\d{2})?$/D', $value) === 1) return 'fractional_iso';
        if (preg_match('/^(?:\d{10}|\d{13})$/D', $value) === 1) return 'epoch_digits';
        return 'other';
    }

    private static function timestamp(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $value, new DateTimeZone('UTC'));
        return $date !== false && $date->format('Y-m-d\\TH:i:s\\Z') === $value;
    }
}
