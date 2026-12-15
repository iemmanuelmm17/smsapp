<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/** Applies inbound SMS compliance keywords and queues owner-scoped auto-replies. */
final class InboundAutomationService
{
    private const MAX_RULES = 100;
    private const MAX_WINDOWS = 100;
    private const STOP_REPLY = 'You have been unsubscribed and will receive no further messages. Reply START to resubscribe.';
    private const START_REPLY = 'You are subscribed again. Reply STOP to unsubscribe.';
    private const HELP_REPLY = 'For assistance, contact the message sender. Reply STOP to unsubscribe.';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Process an already-persisted inbound message exactly once. If a webhook
     * transaction is active, all compliance changes and queued replies join it.
     *
     * @return array{status:string,kind:string,scheduled_message_id:?int}
     */
    public function processMessage(int $ownerId, int $messageId, ?string $processedAt = null): array
    {
        if ($this->pdo->inTransaction()) {
            return $this->processInTransaction($ownerId, $messageId, $processedAt);
        }

        $this->pdo->beginTransaction();
        try {
            $result = $this->processInTransaction($ownerId, $messageId, $processedAt);
            $this->pdo->commit();
            return $result;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    /** @return array{status:string,kind:string,scheduled_message_id:?int} */
    private function processInTransaction(int $ownerId, int $messageId, ?string $processedAt): array
    {
        $messageQuery = $this->pdo->prepare(
            'SELECT id, direction, text, from_num, to_num, occurred_at
             FROM messages WHERE id = :id AND owner_user_id = :owner AND direction = \'inbound\' LIMIT 1'
        );
        $messageQuery->execute([':id' => $messageId, ':owner' => $ownerId]);
        $message = $messageQuery->fetch(PDO::FETCH_ASSOC);
        if (!is_array($message)) {
            throw new \RuntimeException('Inbound message is outside the requested owner scope.');
        }

        $existingQuery = $this->pdo->prepare(
            'SELECT event_kind, status, scheduled_message_id FROM auto_reply_events
             WHERE owner_user_id = :owner AND message_id = :message LIMIT 1'
        );
        $existingQuery->execute([':owner' => $ownerId, ':message' => $messageId]);
        $existing = $existingQuery->fetch(PDO::FETCH_ASSOC);
        if (is_array($existing)) {
            return self::eventResult($existing);
        }

        $now = self::parseTimestamp($processedAt) ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $nowSql = $now->format('Y-m-d\TH:i:s\Z');
        $occurred = self::parseTimestamp((string) $message['occurred_at']) ?? $now;
        $occurred = $occurred->setTimezone(new DateTimeZone('UTC'));
        $keywordKind = $this->classifyKeyword((string) $message['text']);

        $smsNumber = self::normalizePhone((string) $message['to_num']);
        $remoteNumber = self::normalizePhone((string) $message['from_num']);
        if ($smsNumber === null || $remoteNumber === null) {
            $kind = $keywordKind ?? 'no_match';
            if (!$this->insertEvent($ownerId, $messageId, '', '', $kind, null, null, 'suppressed', 'invalid_phone_number', $nowSql)) {
                return $this->existingEventResult($ownerId, $messageId);
            }
            return ['status' => 'suppressed', 'kind' => $kind, 'scheduled_message_id' => null];
        }

        $rule = null;
        $customHelpRule = false;
        if ($keywordKind === null || $keywordKind === 'help') {
            $rule = $this->selectMatchingRule($ownerId, $smsNumber, (string) $message['text'], $occurred);
            if ($rule !== null && $keywordKind === 'help') {
                $customHelpRule = $this->hasCurrentConsent($ownerId, $smsNumber, $remoteNumber)
                    && !$this->isInCooldown($ownerId, (int) $rule['id'], $smsNumber, $remoteNumber, $now);
                if (!$customHelpRule) {
                    $rule = null;
                }
            }
        }

        $kind = match ($keywordKind) {
            'stop', 'start', 'help' => $keywordKind,
            default => $rule !== null ? 'auto_reply' : 'no_match',
        };
        $ruleId = $rule !== null ? (int) $rule['id'] : null;
        $detail = null;
        $initialStatus = 'queued';

        if ($kind === 'no_match') {
            $initialStatus = 'no_match';
            $detail = 'no_rule_match';
        } elseif (!in_array($kind, ['stop', 'start'], true) && !$this->isSenderAssigned($ownerId, $smsNumber)) {
            $initialStatus = 'suppressed';
            $detail = 'sender_not_assigned';
        } elseif ($kind === 'auto_reply') {
            if ($this->isOptedOut($ownerId, $smsNumber, $remoteNumber)) {
                $initialStatus = 'suppressed';
                $detail = 'recipient_opted_out';
            } elseif (!$this->hasCurrentConsent($ownerId, $smsNumber, $remoteNumber)) {
                $initialStatus = 'suppressed';
                $detail = 'consent_required';
            } elseif ($rule !== null && $this->isInCooldown($ownerId, (int) $rule['id'], $smsNumber, $remoteNumber, $now)) {
                $initialStatus = 'suppressed';
                $detail = 'cooldown';
            }
        }

        if (!$this->insertEvent($ownerId, $messageId, $smsNumber, $remoteNumber, $kind, $ruleId, null, $initialStatus, $detail, $nowSql)) {
            return $this->existingEventResult($ownerId, $messageId);
        }

        if (in_array($keywordKind, ['stop', 'start'], true)) {
            $consentStatus = $keywordKind === 'stop' ? 'opted_out' : 'opted_in';
            $this->recordConsentTransition($ownerId, $smsNumber, $remoteNumber, $consentStatus, $occurred, $now);
            if ($this->currentConsentStatus($ownerId, $smsNumber, $remoteNumber) !== $consentStatus) {
                $this->updateEventStatus($ownerId, $messageId, 'suppressed', 'superseded_keyword_event', $nowSql);
                return ['status' => 'suppressed', 'kind' => $kind, 'scheduled_message_id' => null];
            }
            if ($keywordKind === 'stop') {
                $this->cancelQueuedOutbound($ownerId, $smsNumber, $remoteNumber, $nowSql);
            }
        }

        if ($initialStatus === 'queued' && !$this->isSenderAssigned($ownerId, $smsNumber)) {
            $this->updateEventStatus($ownerId, $messageId, 'suppressed', 'sender_not_assigned', $nowSql);
            return ['status' => 'suppressed', 'kind' => $kind, 'scheduled_message_id' => null];
        }
        if ($initialStatus !== 'queued') {
            return ['status' => $initialStatus, 'kind' => $kind, 'scheduled_message_id' => null];
        }

        $body = match ($keywordKind) {
            'stop' => self::STOP_REPLY,
            'start' => self::START_REPLY,
            'help' => $customHelpRule && $rule !== null ? trim((string) $rule['message_text']) : self::HELP_REPLY,
            default => trim((string) ($rule['message_text'] ?? '')),
        };
        $complianceKind = in_array($keywordKind, ['stop', 'start', 'help'], true) ? $keywordKind : null;
        $scheduledId = $this->queueReply($ownerId, $messageId, $smsNumber, $remoteNumber, $body, $ruleId, $complianceKind, $nowSql);
        $this->linkScheduledMessage($ownerId, $messageId, $scheduledId, $nowSql);

        return ['status' => 'queued', 'kind' => $kind, 'scheduled_message_id' => $scheduledId];
    }

    public function classifyKeyword(string $body): ?string
    {
        if (preg_match('/[\p{L}\p{N}]+/u', trim($body), $matches) !== 1) {
            return null;
        }
        $first = self::lower($matches[0]);
        if (in_array($first, ['stop', 'stopall', 'unsubscribe', 'cancel', 'end', 'quit'], true)) {
            return 'stop';
        }
        if (in_array($first, ['start', 'unstop'], true)) {
            return 'start';
        }
        if (in_array($first, ['help', 'info'], true)) {
            return 'help';
        }
        return null;
    }

    /** @return array<string,mixed>|null */
    private function selectMatchingRule(int $ownerId, string $smsNumber, string $body, DateTimeImmutable $instant): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM auto_replies
             WHERE owner_user_id = :owner AND sms_number = :sms AND enabled = 1
             ORDER BY priority DESC, id ASC LIMIT ' . self::MAX_RULES
        );
        $statement->execute([':owner' => $ownerId, ':sms' => $smsNumber]);
        $rules = $statement->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rules as $rule) {
            if (!$this->matchesTriggers((string) ($rule['keyword_triggers'] ?? ''), $body)) {
                continue;
            }
            if (!$this->isRuleActive($rule, $instant)) {
                continue;
            }
            if (trim((string) ($rule['message_text'] ?? '')) === '') {
                continue;
            }
            return $rule;
        }
        return null;
    }

    private function matchesTriggers(string $json, string $body): bool
    {
        $triggers = json_decode($json, true);
        if (!is_array($triggers) || !array_is_list($triggers) || $triggers === []) {
            return false;
        }
        $text = self::lower(trim($body));
        foreach (array_slice($triggers, 0, 100) as $trigger) {
            $mode = 'contains';
            if (is_array($trigger)) {
                $keyword = is_string($trigger['keyword'] ?? null) ? trim($trigger['keyword']) : '';
                $candidateMode = strtolower((string) ($trigger['match_type'] ?? $trigger['mode'] ?? 'contains'));
                if (in_array($candidateMode, ['exact', 'starts_with', 'contains'], true)) {
                    $mode = $candidateMode;
                }
            } elseif (is_string($trigger)) {
                $keyword = trim($trigger);
            } else {
                continue;
            }
            if ($keyword === '' || strlen($keyword) > 256) {
                continue;
            }
            $needle = self::lower($keyword);
            if ($mode === 'exact' && $text === $needle) {
                return true;
            }
            if ($mode === 'starts_with' && str_starts_with($text, $needle)) {
                return true;
            }
            if ($mode === 'contains' && str_contains($text, $needle)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string,mixed> $rule */
    private function isRuleActive(array $rule, DateTimeImmutable $instant): bool
    {
        $timezoneName = trim((string) ($rule['timezone'] ?? 'UTC'));
        if (!in_array($timezoneName, DateTimeZone::listIdentifiers(), true) && $timezoneName !== 'UTC') {
            return false;
        }
        try {
            $timezone = new DateTimeZone($timezoneName);
        } catch (Throwable) {
            return false;
        }
        $local = $instant->setTimezone($timezone);
        $start = trim((string) ($rule['starts_at'] ?? ''));
        $end = trim((string) ($rule['ends_at'] ?? ''));
        if (($start !== '' || $end !== '') && !$this->withinDateBounds($start, $end, $local, $timezone)) {
            return false;
        }

        $scheduleType = (string) ($rule['schedule_type'] ?? '');
        if ($scheduleType === 'date_range') {
            return $start !== '' || $end !== '';
        }
        if ($scheduleType !== 'weekly') {
            return false;
        }

        $windows = $this->pdo->prepare(
            'SELECT w.day_of_week, w.start_time, w.end_time
             FROM auto_reply_windows w
             JOIN auto_replies r ON r.id = w.auto_reply_id
             WHERE w.auto_reply_id = :rule AND r.owner_user_id = :owner
               AND r.sms_number = :sms AND r.enabled = 1 AND w.enabled = 1
             ORDER BY w.day_of_week, w.window_order, w.id LIMIT ' . self::MAX_WINDOWS
        );
        $windows->execute([
            ':rule' => (int) $rule['id'],
            ':owner' => (int) $rule['owner_user_id'],
            ':sms' => (string) $rule['sms_number'],
        ]);
        $rows = $windows->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return false;
        }

        $weekday = (int) $local->format('w'); // 0 = Sunday, matching auto_reply_windows.
        $minute = ((int) $local->format('G') * 60) + (int) $local->format('i');
        foreach ($rows as $window) {
            $day = (int) $window['day_of_week'];
            $windowStart = self::parseMinute((string) $window['start_time']);
            $windowEnd = self::parseMinute((string) $window['end_time']);
            if ($windowStart === null || $windowEnd === null || $day < 0 || $day > 6) {
                continue;
            }
            if ($windowStart === $windowEnd) {
                if ($weekday === $day) {
                    return true;
                }
            } elseif ($windowStart < $windowEnd) {
                if ($weekday === $day && $minute >= $windowStart && $minute < $windowEnd) {
                    return true;
                }
            } else {
                $nextDay = ($day + 1) % 7;
                if (($weekday === $day && $minute >= $windowStart)
                    || ($weekday === $nextDay && $minute < $windowEnd)) {
                    return true;
                }
            }
        }
        return false;
    }

    private function withinDateBounds(string $start, string $end, DateTimeImmutable $local, DateTimeZone $timezone): bool
    {
        try {
            if ($start !== '') {
                $startAt = new DateTimeImmutable($start, $timezone);
                if ($local < $startAt) {
                    return false;
                }
            }
            if ($end !== '') {
                $dateOnly = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $end) === 1;
                $endAt = new DateTimeImmutable($end, $timezone);
                if ($dateOnly) {
                    $endAt = $endAt->modify('+1 day');
                    if ($local >= $endAt) {
                        return false;
                    }
                } elseif ($local > $endAt) {
                    return false;
                }
            }
        } catch (Throwable) {
            return false;
        }
        return true;
    }

    private function isInCooldown(int $ownerId, int $ruleId, string $sms, string $remote, DateTimeImmutable $now): bool
    {
        $query = $this->pdo->prepare(
            'SELECT cooldown_hours FROM auto_replies WHERE id = :rule AND owner_user_id = :owner AND sms_number = :sms LIMIT 1'
        );
        $query->execute([':rule' => $ruleId, ':owner' => $ownerId, ':sms' => $sms]);
        $cooldownHours = $query->fetchColumn();
        $hours = is_numeric($cooldownHours) ? max(0, min(8760, (int) $cooldownHours)) : 0;
        if ($hours === 0) {
            return false;
        }
        $cutoff = $now->modify('-' . $hours . ' hours')->format('Y-m-d\TH:i:s\Z');
        $statement = $this->pdo->prepare(
            "SELECT 1 FROM auto_reply_events
             WHERE owner_user_id = :owner AND auto_reply_id = :rule AND sms_number = :sms AND remote_number = :remote
               AND status IN ('queued', 'sent', 'failed', 'uncertain') AND created_at >= :cutoff
             LIMIT 1"
        );
        $statement->execute([
            ':owner' => $ownerId,
            ':rule' => $ruleId,
            ':sms' => $sms,
            ':remote' => $remote,
            ':cutoff' => $cutoff,
        ]);
        return $statement->fetchColumn() !== false;
    }

    private function isSenderAssigned(int $ownerId, string $sms): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM user_numbers un
             JOIN sms_numbers sn ON sn.id = un.sms_number_id
             JOIN user_ns_links l ON l.user_id = un.user_id
             WHERE un.user_id = :owner AND sn.ns_number = :sms AND sn.active = 1
               AND sn.ns_domain = l.ns_domain AND sn.owner_ns_user = l.ns_user LIMIT 1'
        );
        $statement->execute([':owner' => $ownerId, ':sms' => $sms]);
        return $statement->fetchColumn() !== false;
    }

    private function hasCurrentConsent(int $ownerId, string $sms, string $remote): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT consent_status FROM consent_log
             WHERE owner_user_id = :owner AND sms_number = :sms AND remote_number = :remote
             ORDER BY occurred_at DESC, id DESC LIMIT 1'
        );
        $statement->execute([':owner' => $ownerId, ':sms' => $sms, ':remote' => $remote]);
        $status = $statement->fetchColumn();
        return $status === 'opted_in' && !$this->isOptedOut($ownerId, $sms, $remote);
    }

    private function currentConsentStatus(int $ownerId, string $sms, string $remote): ?string
    {
        $statement = $this->pdo->prepare(
            'SELECT consent_status FROM consent_log
             WHERE owner_user_id = :owner AND sms_number = :sms AND remote_number = :remote
             ORDER BY occurred_at DESC, id DESC LIMIT 1'
        );
        $statement->execute([':owner' => $ownerId, ':sms' => $sms, ':remote' => $remote]);
        $status = $statement->fetchColumn();
        return is_string($status) ? $status : null;
    }

    private function isOptedOut(int $ownerId, string $sms, string $remote): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM opt_outs WHERE owner_user_id = :owner AND sms_number = :sms AND remote_number = :remote
              AND (opted_in_at IS NULL OR opted_out_at > opted_in_at) LIMIT 1'
        );
        $statement->execute([':owner' => $ownerId, ':sms' => $sms, ':remote' => $remote]);
        return $statement->fetchColumn() !== false;
    }

    private function recordConsentTransition(int $ownerId, string $sms, string $remote, string $status, DateTimeImmutable $occurred, DateTimeImmutable $now): void
    {
        $occurredAt = $occurred->format('Y-m-d\TH:i:s\Z');
        $nowSql = $now->format('Y-m-d\TH:i:s\Z');
        $source = $status === 'opted_out' ? 'inbound_keyword_stop' : 'inbound_keyword_start';
        $consentText = $status === 'opted_out' ? 'Inbound SMS STOP keyword.' : 'Inbound SMS START keyword.';
        $log = $this->pdo->prepare(
            'INSERT INTO consent_log (owner_user_id, sms_number, remote_number, consent_status, source, consent_text,
                source_ip_hash, occurred_at, retained_until)
             VALUES (:owner, :sms, :remote, :status, :source, :text, NULL, :occurred, :retained)'
        );
        $log->execute([
            ':owner' => $ownerId,
            ':sms' => $sms,
            ':remote' => $remote,
            ':status' => $status,
            ':source' => $source,
            ':text' => $consentText,
            ':occurred' => $occurredAt,
            ':retained' => $occurred->modify('+5 years')->format('Y-m-d\TH:i:s\Z'),
        ]);

        $find = $this->pdo->prepare(
            'SELECT opted_out_at, opted_in_at FROM opt_outs
             WHERE owner_user_id = :owner AND sms_number = :sms AND remote_number = :remote LIMIT 1'
        );
        $find->execute([':owner' => $ownerId, ':sms' => $sms, ':remote' => $remote]);
        $state = $find->fetch(PDO::FETCH_ASSOC);
        if (!is_array($state)) {
            $epoch = '1970-01-01T00:00:00Z';
            $optedOutAt = $status === 'opted_out' ? $occurredAt : $epoch;
            $optedInAt = $status === 'opted_in' ? $occurredAt : null;
            $insert = $this->pdo->prepare(
                'INSERT INTO opt_outs (owner_user_id, sms_number, remote_number, source, opted_out_at, opted_in_at, created_at, updated_at)
                 VALUES (:owner, :sms, :remote, :source, :opted_out, :opted_in, :created, :updated)'
            );
            $insert->execute([
                ':owner' => $ownerId,
                ':sms' => $sms,
                ':remote' => $remote,
                ':source' => $source,
                ':opted_out' => $optedOutAt,
                ':opted_in' => $optedInAt,
                ':created' => $nowSql,
                ':updated' => $nowSql,
            ]);
            return;
        }

        $lastStateAt = max((string) $state['opted_out_at'], (string) ($state['opted_in_at'] ?? ''));
        if ($occurredAt < $lastStateAt) {
            return;
        }
        if ($status === 'opted_out') {
            $update = $this->pdo->prepare(
                'UPDATE opt_outs SET opted_out_at = :at, source = :source, updated_at = :updated
                 WHERE owner_user_id = :owner AND sms_number = :sms AND remote_number = :remote'
            );
        } else {
            $update = $this->pdo->prepare(
                'UPDATE opt_outs SET opted_in_at = :at, source = :source, updated_at = :updated
                 WHERE owner_user_id = :owner AND sms_number = :sms AND remote_number = :remote'
            );
        }
        $update->execute([
            ':at' => $occurredAt,
            ':source' => $source,
            ':updated' => $nowSql,
            ':owner' => $ownerId,
            ':sms' => $sms,
            ':remote' => $remote,
        ]);
    }

    private function cancelQueuedOutbound(int $ownerId, string $sms, string $remote, string $now): void
    {
        $events = $this->pdo->prepare(
            "UPDATE auto_reply_events SET status = 'cancelled', detail_code = 'recipient_opted_out', updated_at = :now
             WHERE owner_user_id = :event_owner AND status = 'queued' AND scheduled_message_id IN (
                 SELECT id FROM scheduled_messages WHERE owner_user_id = :scheduled_owner AND sms_number = :sms
                   AND recipient_number = :remote AND status = 'queued'
             )"
        );
        $events->execute([':now' => $now, ':event_owner' => $ownerId, ':scheduled_owner' => $ownerId, ':sms' => $sms, ':remote' => $remote]);
        $scheduled = $this->pdo->prepare(
            "UPDATE scheduled_messages SET status = 'cancelled', last_error_code = 'recipient_opted_out', updated_at = :now
             WHERE owner_user_id = :owner AND sms_number = :sms AND recipient_number = :remote AND status = 'queued'"
        );
        $scheduled->execute([':now' => $now, ':owner' => $ownerId, ':sms' => $sms, ':remote' => $remote]);

        $campaigns = $this->pdo->prepare(
            "UPDATE campaign_recipients SET status = 'opted_out', last_error_code = 'recipient_opted_out', updated_at = :now
             WHERE recipient_number = :remote AND status = 'queued' AND campaign_id IN (
                 SELECT id FROM campaigns WHERE owner_user_id = :owner AND sms_number = :sms
             )"
        );
        $campaigns->execute([':now' => $now, ':remote' => $remote, ':owner' => $ownerId, ':sms' => $sms]);
    }

    private function queueReply(int $ownerId, int $messageId, string $sms, string $remote, string $body, ?int $ruleId, ?string $complianceKind, string $now): int
    {
        $body = trim($body);
        if ($body === '' || strlen($body) > 20_000) {
            throw new \RuntimeException('The configured auto-reply text is invalid.');
        }
        $recipients = json_encode([$remote], JSON_THROW_ON_ERROR);
        $idempotencyKey = 'phase5-inbound:' . $ownerId . ':' . $messageId;
        $statement = $this->pdo->prepare(
            'INSERT INTO scheduled_messages (
                owner_user_id, sms_number, recipient_number, body, attachment_ids_json,
                scheduled_at, timezone, recurrence_rule, status, attempts, max_lateness_seconds,
                created_at, updated_at, message_type, recipients_json, session_id, idempotency_key,
                max_attempts, source_message_id, auto_reply_rule_id, compliance_kind
             ) VALUES (
                :owner, :sms, :remote, :body, \'[]\', :scheduled_at, \'UTC\', NULL, \'queued\', 0, 86400,
                :created_at, :updated_at, \'sms\', :recipients, NULL, :idempotency_key,
                5, :source_message_id, :rule, :compliance_kind
             )'
        );
        $statement->execute([
            ':owner' => $ownerId,
            ':sms' => $sms,
            ':remote' => $remote,
            ':body' => $body,
            ':scheduled_at' => $now,
            ':created_at' => $now,
            ':updated_at' => $now,
            ':recipients' => $recipients,
            ':idempotency_key' => $idempotencyKey,
            ':source_message_id' => $messageId,
            ':rule' => $ruleId,
            ':compliance_kind' => $complianceKind,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    private function insertEvent(int $owner, int $message, string $sms, string $remote, string $kind, ?int $rule, ?int $scheduled, string $status, ?string $detail, string $now): bool
    {
        $statement = $this->pdo->prepare(
            'INSERT OR IGNORE INTO auto_reply_events (
                owner_user_id, message_id, sms_number, remote_number, event_kind, auto_reply_id,
                scheduled_message_id, status, detail_code, created_at, updated_at
             ) VALUES (:owner, :message, :sms, :remote, :kind, :rule, :scheduled, :status, :detail, :created, :updated)'
        );
        $statement->execute([
            ':owner' => $owner,
            ':message' => $message,
            ':sms' => $sms,
            ':remote' => $remote,
            ':kind' => $kind,
            ':rule' => $rule,
            ':scheduled' => $scheduled,
            ':status' => $status,
            ':detail' => $detail,
            ':created' => $now,
            ':updated' => $now,
        ]);
        return $statement->rowCount() === 1;
    }

    /** @return array{status:string,kind:string,scheduled_message_id:?int} */
    private function existingEventResult(int $owner, int $message): array
    {
        $statement = $this->pdo->prepare(
            'SELECT event_kind, status, scheduled_message_id FROM auto_reply_events
             WHERE owner_user_id = :owner AND message_id = :message LIMIT 1'
        );
        $statement->execute([':owner' => $owner, ':message' => $message]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new \RuntimeException('The inbound automation event could not be read after a duplicate.');
        }
        return self::eventResult($row);
    }

    /** @param array<string,mixed> $row @return array{status:string,kind:string,scheduled_message_id:?int} */
    private static function eventResult(array $row): array
    {
        return [
            'status' => (string) $row['status'],
            'kind' => (string) $row['event_kind'],
            'scheduled_message_id' => $row['scheduled_message_id'] === null ? null : (int) $row['scheduled_message_id'],
        ];
    }

    private function updateEventStatus(int $owner, int $message, string $status, ?string $detail, string $now): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE auto_reply_events SET status = :status, detail_code = :detail, updated_at = :now
             WHERE owner_user_id = :owner AND message_id = :message'
        );
        $statement->execute([':status' => $status, ':detail' => $detail, ':now' => $now, ':owner' => $owner, ':message' => $message]);
    }

    private function linkScheduledMessage(int $owner, int $message, int $scheduled, string $now): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE auto_reply_events SET scheduled_message_id = :scheduled, status = \'queued\', detail_code = NULL, updated_at = :now
             WHERE owner_user_id = :owner AND message_id = :message'
        );
        $statement->execute([':scheduled' => $scheduled, ':now' => $now, ':owner' => $owner, ':message' => $message]);
    }

    private static function parseTimestamp(?string $value): ?DateTimeImmutable
    {
        $value = trim((string) $value);
        if ($value === '' || strlen($value) > 64) {
            return null;
        }
        try {
            return new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }
    }

    private static function normalizePhone(string $value): ?string
    {
        try {
            return PhoneNumber::normalize($value);
        } catch (Throwable) {
            return null;
        }
    }

    private static function lower(string $value): string
    {
        if (function_exists('mb_strtolower')) {
            return mb_strtolower($value, 'UTF-8');
        }
        return strtolower($value);
    }

    private static function parseMinute(string $value): ?int
    {
        if (preg_match('/^(\d{2}):(\d{2})(?::\d{2})?$/D', trim($value), $matches) !== 1) {
            return null;
        }
        $hour = (int) $matches[1];
        $minute = (int) $matches[2];
        if ($hour > 23 || $minute > 59) {
            return null;
        }
        return ($hour * 60) + $minute;
    }
}
