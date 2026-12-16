<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/** Correlates provider-confirmed outbound MMS records with their private uploaded media. */
final class OutboundMediaLinker
{
    private const MATCH_WINDOW_SECONDS = 900;
    private const MAX_CANDIDATES = 2_000;

    private readonly MediaStorage $media;

    public function __construct(private readonly PDO $pdo, ?MediaStorage $media = null)
    {
        $this->media = $media ?? new MediaStorage($pdo);
    }

    public function linkFromWebhook(
        int $ownerId,
        int $messageId,
        string $providerMessageId,
        string $sessionId,
        string $fromNumber,
        string $toNumber,
        string $body,
        string $occurredAt,
        string $receivedAt,
        bool $isMms = false
    ): int {
        if (!$isMms || $ownerId < 1 || $messageId < 1 || $providerMessageId === '' || strlen($providerMessageId) > 255
            || !$this->isOwnedOutboundMessage($ownerId, $messageId, $providerMessageId)) {
            return 0;
        }

        $direct = array_merge(
            $this->scheduledCandidatesByProviderId($ownerId, $messageId, $providerMessageId),
            $this->campaignCandidatesByProviderId($ownerId, $messageId, $providerMessageId)
        );
        if ($direct !== []) {
            return count($direct) === 1 ? $this->attachCandidate($direct[0], $ownerId, $messageId, $providerMessageId) : 0;
        }

        $timeWindows = $this->timeWindows($occurredAt, $receivedAt);
        if ($timeWindows === []) {
            return 0;
        }
        $candidates = array_merge(
            $this->recentScheduledCandidates($ownerId, $body, $timeWindows, $isMms),
            $this->recentCampaignCandidates($ownerId, $body, $timeWindows, $isMms)
        );
        if (count($candidates) > self::MAX_CANDIDATES) {
            return 0;
        }

        $matches = [];
        foreach ($candidates as $candidate) {
            if ($this->candidateMatchesMessage($candidate, $ownerId, $sessionId, $fromNumber, $toNumber, $body, $occurredAt, $receivedAt, $isMms)) {
                $matches[] = $candidate;
                if (count($matches) > 1) {
                    return 0;
                }
            }
        }
        return count($matches) === 1
            ? $this->attachCandidate($matches[0], $ownerId, $messageId, $providerMessageId)
            : 0;
    }

    private function isOwnedOutboundMessage(int $ownerId, int $messageId, string $providerMessageId): bool
    {
        $query = $this->pdo->prepare(
            "SELECT 1 FROM messages WHERE id = :message_id AND owner_user_id = :owner_id
                AND ns_message_id = :provider_message_id AND direction = 'outbound' LIMIT 1"
        );
        $query->execute([
            ':message_id' => $messageId,
            ':owner_id' => $ownerId,
            ':provider_message_id' => $providerMessageId,
        ]);
        return $query->fetchColumn() !== false;
    }

    /** @return list<array<string,mixed>> */
    private function scheduledCandidatesByProviderId(int $ownerId, int $messageId, string $providerMessageId): array
    {
        $query = $this->pdo->prepare(
            'SELECT id AS job_id, NULL AS campaign_id, owner_user_id, sms_number, body, session_id,
                    recipients_json, attachment_ids_json, status, last_error_code, claimed_at, sent_at,
                    provider_message_id, message_id
             FROM scheduled_messages
             WHERE owner_user_id = :owner_id AND provider_message_id = :provider_message_id
                AND attachment_ids_json <> \'[]\' AND (message_id IS NULL OR message_id = :message_id)
             LIMIT 2'
        );
        $query->execute([
            ':owner_id' => $ownerId,
            ':provider_message_id' => $providerMessageId,
            ':message_id' => $messageId,
        ]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['kind'] = 'scheduled';
            $row['job_id'] = (int) $row['job_id'];
            $row['owner_user_id'] = (int) $row['owner_user_id'];
            $row['recipients'] = $this->decodeRecipients((string) $row['recipients_json']);
            $row['session_id'] = $row['session_id'] !== null ? (string) $row['session_id'] : null;
            $row['message_id'] = $row['message_id'] !== null ? (int) $row['message_id'] : null;
        }
        unset($row);
        return $rows;
    }

    /** @return list<array<string,mixed>> */
    private function campaignCandidatesByProviderId(int $ownerId, int $messageId, string $providerMessageId): array
    {
        $query = $this->pdo->prepare(
            'SELECT r.id AS job_id, r.campaign_id, c.owner_user_id, c.sms_number, c.body,
                    NULL AS session_id, r.recipient_number, c.attachment_ids_json,
                    r.status, r.last_error_code, r.claimed_at, r.sent_at, r.provider_message_id, r.message_id
             FROM campaign_recipients r
             JOIN campaigns c ON c.id = r.campaign_id
             WHERE c.owner_user_id = :owner_id AND r.provider_message_id = :provider_message_id
                AND c.attachment_ids_json <> \'[]\' AND (r.message_id IS NULL OR r.message_id = :message_id)
             LIMIT 2'
        );
        $query->execute([
            ':owner_id' => $ownerId,
            ':provider_message_id' => $providerMessageId,
            ':message_id' => $messageId,
        ]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['kind'] = 'campaign';
            $row['job_id'] = (int) $row['job_id'];
            $row['campaign_id'] = (int) $row['campaign_id'];
            $row['owner_user_id'] = (int) $row['owner_user_id'];
            $row['recipients'] = [(string) $row['recipient_number']];
            $row['message_id'] = $row['message_id'] !== null ? (int) $row['message_id'] : null;
        }
        unset($row);
        return $rows;
    }

    /** @param list<array{from:string,to:string}> $windows @return list<array<string,mixed>> */
    private function recentScheduledCandidates(int $ownerId, string $body, array $windows, bool $isMms): array
    {
        [$timeConditions, $timeParameters] = $this->timeConditions('claimed_at', 'sent_at', $windows, 'scheduled');
        // Provider-required MMS captions (often the filename) differ from the
        // separately queued SMS text. Scope by attachment, sender, recipient,
        // conversation, and dispatch time instead of comparing that caption.
        $bodyCondition = $isMms ? "attachment_ids_json <> '[]'" : 'body = :body';
        $query = $this->pdo->prepare(
            'SELECT id AS job_id, NULL AS campaign_id, owner_user_id, sms_number, body, session_id,
                    recipients_json, attachment_ids_json, status, last_error_code, claimed_at, sent_at,
                    provider_message_id, message_id
             FROM scheduled_messages
             WHERE owner_user_id = :owner_id
                AND ' . $bodyCondition . '
                AND attachment_ids_json <> \'[]\'
                AND (provider_message_id IS NULL OR provider_message_id = \'\')
                AND (message_id IS NULL OR message_id = :message_id)
                AND (status IN (\'claimed\', \'sent\') OR (status = \'failed\' AND last_error_code = \'delivery_uncertain\'))
                AND ' . $timeConditions . '
             ORDER BY COALESCE(sent_at, claimed_at) DESC, id DESC LIMIT ' . (self::MAX_CANDIDATES + 1)
        );
        $parameters = array_merge([':owner_id' => $ownerId, ':message_id' => 0], $timeParameters);
        if (!$isMms && trim($body) !== '') {
            $parameters[':body'] = $body;
        }
        $query->execute($parameters);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['kind'] = 'scheduled';
            $row['job_id'] = (int) $row['job_id'];
            $row['owner_user_id'] = (int) $row['owner_user_id'];
            $row['recipients'] = $this->decodeRecipients((string) $row['recipients_json']);
            $row['session_id'] = $row['session_id'] !== null ? (string) $row['session_id'] : null;
            $row['message_id'] = $row['message_id'] !== null ? (int) $row['message_id'] : null;
        }
        unset($row);
        return $rows;
    }

    /** @param list<array{from:string,to:string}> $windows @return list<array<string,mixed>> */
    private function recentCampaignCandidates(int $ownerId, string $body, array $windows, bool $isMms): array
    {
        [$timeConditions, $timeParameters] = $this->timeConditions('r.claimed_at', 'r.sent_at', $windows, 'campaign');
        $bodyCondition = $isMms ? "c.attachment_ids_json <> '[]'" : 'c.body = :body';
        $query = $this->pdo->prepare(
            'SELECT r.id AS job_id, r.campaign_id, c.owner_user_id, c.sms_number, c.body,
                    NULL AS session_id, r.recipient_number, c.attachment_ids_json,
                    r.status, r.last_error_code, r.claimed_at, r.sent_at, r.provider_message_id, r.message_id
             FROM campaign_recipients r
             JOIN campaigns c ON c.id = r.campaign_id
             WHERE c.owner_user_id = :owner_id
                AND ' . $bodyCondition . '
                AND c.attachment_ids_json <> \'[]\'
                AND (r.provider_message_id IS NULL OR r.provider_message_id = \'\')
                AND (r.message_id IS NULL OR r.message_id = :message_id)
                AND (r.status IN (\'sending\', \'sent\', \'delivered\') OR (r.status = \'failed\' AND r.last_error_code = \'delivery_uncertain\'))
                AND ' . $timeConditions . '
             ORDER BY COALESCE(r.sent_at, r.claimed_at) DESC, r.id DESC LIMIT ' . (self::MAX_CANDIDATES + 1)
        );
        $parameters = array_merge([':owner_id' => $ownerId, ':message_id' => 0], $timeParameters);
        if (!$isMms && trim($body) !== '') {
            $parameters[':body'] = $body;
        }
        $query->execute($parameters);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['kind'] = 'campaign';
            $row['job_id'] = (int) $row['job_id'];
            $row['campaign_id'] = (int) $row['campaign_id'];
            $row['owner_user_id'] = (int) $row['owner_user_id'];
            $row['recipients'] = [(string) $row['recipient_number']];
            $row['message_id'] = $row['message_id'] !== null ? (int) $row['message_id'] : null;
        }
        unset($row);
        return $rows;
    }

    /** @param list<array{from:string,to:string}> $windows @return array{0:string,1:array<string,string>} */
    private function timeConditions(string $claimedColumn, string $sentColumn, array $windows, string $prefix): array
    {
        $conditions = [];
        $parameters = [];
        foreach ($windows as $index => $window) {
            $claimFrom = ':' . $prefix . '_claim_from_' . $index;
            $claimTo = ':' . $prefix . '_claim_to_' . $index;
            $sentFrom = ':' . $prefix . '_sent_from_' . $index;
            $sentTo = ':' . $prefix . '_sent_to_' . $index;
            $conditions[] = '((' . $claimedColumn . ' >= ' . $claimFrom . ' AND ' . $claimedColumn . ' <= ' . $claimTo . ')
                OR (' . $sentColumn . ' >= ' . $sentFrom . ' AND ' . $sentColumn . ' <= ' . $sentTo . '))';
            $parameters[$claimFrom] = $window['from'];
            $parameters[$claimTo] = $window['to'];
            $parameters[$sentFrom] = $window['from'];
            $parameters[$sentTo] = $window['to'];
        }
        return ['(' . implode(' OR ', $conditions) . ')', $parameters];
    }

    /** @param array<string,mixed> $candidate */
    private function candidateMatchesMessage(
        array $candidate,
        int $ownerId,
        string $sessionId,
        string $fromNumber,
        string $toNumber,
        string $body,
        string $occurredAt,
        string $receivedAt,
        bool $isMms
    ): bool {
        $mediaIds = $this->decodeMediaIds((string) ($candidate['attachment_ids_json'] ?? '[]'));
        $bodyMatches = (string) ($candidate['body'] ?? '') === $body;
        $mediaMmsMatches = $isMms && $mediaIds !== [];
        // Campaign text SMS events never qualify as MMS media-link events.
        $campaignTextEvent = ($candidate['kind'] ?? '') === 'campaign' && !$isMms && trim($body) !== '';
        if ((int) ($candidate['owner_user_id'] ?? 0) !== $ownerId
            || $campaignTextEvent
            || (!$bodyMatches && !$mediaMmsMatches)
            || (int) ($candidate['message_id'] ?? 0) > 0
            || $mediaIds === []) {
            return false;
        }
        if (($candidate['status'] ?? '') === 'failed' && ($candidate['last_error_code'] ?? '') !== 'delivery_uncertain') {
            return false;
        }
        if (($candidate['provider_message_id'] ?? null) !== null && (string) $candidate['provider_message_id'] !== '') {
            return false;
        }
        $expected = $candidate['recipients'] ?? [];
        if (!is_array($expected) || $expected === []) {
            return false;
        }
        $expected = array_values(array_unique(array_map('strval', $expected)));
        sort($expected, SORT_STRING);

        $knownSessionId = is_string($candidate['session_id'] ?? null) ? (string) $candidate['session_id'] : '';
        if ($knownSessionId !== '' && $knownSessionId !== $sessionId) {
            return false;
        }
        $sessionNumbers = $this->sessionNumbers($ownerId, $sessionId);
        sort($sessionNumbers, SORT_STRING);
        $sessionMatches = $sessionNumbers !== [] && $sessionNumbers === $expected;

        $sender = $this->normalizeNumber((string) ($candidate['sms_number'] ?? ''));
        if ($sender === null) {
            return false;
        }
        $addresses = $this->numbersFromFields($fromNumber, $toNumber);
        $senderSeen = in_array($sender, $addresses, true);
        $eventRecipients = array_values(array_diff($addresses, [$sender]));
        sort($eventRecipients, SORT_STRING);
        $addressRecipientsMatch = $eventRecipients === $expected;

        if (!$sessionMatches && (!$senderSeen || !$addressRecipientsMatch)) {
            return false;
        }
        return $this->candidateIsNearDispatch($candidate, $occurredAt, $receivedAt);
    }

    /** @param array<string,mixed> $candidate */
    private function candidateIsNearDispatch(array $candidate, string $occurredAt, string $receivedAt): bool
    {
        $jobTimes = [];
        foreach (['claimed_at', 'sent_at'] as $field) {
            $value = is_string($candidate[$field] ?? null) ? (string) $candidate[$field] : '';
            $timestamp = $this->parseTimestamp($value);
            if ($timestamp !== null) {
                $jobTimes[] = $timestamp;
            }
        }
        if ($jobTimes === []) {
            return false;
        }
        foreach ([$occurredAt, $receivedAt] as $eventTime) {
            $eventTimestamp = $this->parseTimestamp($eventTime);
            if ($eventTimestamp === null) {
                continue;
            }
            foreach ($jobTimes as $jobTimestamp) {
                if (abs($eventTimestamp - $jobTimestamp) <= self::MATCH_WINDOW_SECONDS) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return list<string> */
    private function numbersFromFields(string ...$fields): array
    {
        $numbers = [];
        foreach ($fields as $field) {
            foreach (preg_split('/[,;|]+/', $field) ?: [] as $candidate) {
                $number = $this->normalizeNumber($candidate);
                if ($number !== null && !in_array($number, $numbers, true)) {
                    $numbers[] = $number;
                }
            }
        }
        sort($numbers, SORT_STRING);
        return $numbers;
    }

    private function normalizeNumber(string $number): ?string
    {
        try {
            return PhoneNumber::normalize($number);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return list<string> */
    private function sessionNumbers(int $ownerId, string $sessionId): array
    {
        if ($sessionId === '' || strlen($sessionId) > 255) {
            return [];
        }
        $query = $this->pdo->prepare(
            'SELECT remote, participants FROM sessions_cache WHERE owner_user_id = :owner_id AND session_id = :session_id LIMIT 1'
        );
        $query->execute([':owner_id' => $ownerId, ':session_id' => $sessionId]);
        $session = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($session)) {
            return [];
        }
        foreach (['remote', 'participants'] as $field) {
            $numbers = $this->numbersFromFields((string) ($session[$field] ?? ''));
            if ($numbers !== []) {
                return $numbers;
            }
        }
        return [];
    }

    /** @param array<string,mixed> $candidate */
    private function attachCandidate(array $candidate, int $ownerId, int $messageId, string $providerMessageId): int
    {
        $mediaIds = $this->decodeMediaIds((string) ($candidate['attachment_ids_json'] ?? '[]'));
        if ($mediaIds === [] || (int) ($candidate['owner_user_id'] ?? 0) !== $ownerId) {
            return 0;
        }
        if ($candidate['kind'] === 'scheduled') {
            $update = $this->pdo->prepare(
                'UPDATE scheduled_messages SET message_id = :message_id,
                    provider_message_id = CASE WHEN provider_message_id IS NULL OR provider_message_id = \'\'
                        THEN :provider_message_id ELSE provider_message_id END
                 WHERE id = :job_id AND owner_user_id = :owner_id
                    AND (message_id IS NULL OR message_id = :expected_message_id)
                    AND (provider_message_id IS NULL OR provider_message_id = \'\' OR provider_message_id = :expected_provider_message_id)'
            );
            $update->execute([
                ':message_id' => $messageId,
                ':expected_message_id' => $messageId,
                ':provider_message_id' => $providerMessageId,
                ':expected_provider_message_id' => $providerMessageId,
                ':job_id' => (int) $candidate['job_id'],
                ':owner_id' => $ownerId,
            ]);
            if (!$this->scheduledJobLinked((int) $candidate['job_id'], $ownerId, $messageId)) {
                return 0;
            }
        } elseif ($candidate['kind'] === 'campaign') {
            $update = $this->pdo->prepare(
                'UPDATE campaign_recipients SET message_id = :message_id,
                    provider_message_id = CASE WHEN provider_message_id IS NULL OR provider_message_id = \'\'
                        THEN :provider_message_id ELSE provider_message_id END
                 WHERE id = :job_id AND campaign_id = :campaign_id
                    AND (message_id IS NULL OR message_id = :expected_message_id)
                    AND (provider_message_id IS NULL OR provider_message_id = \'\' OR provider_message_id = :expected_provider_message_id)
                    AND EXISTS (SELECT 1 FROM campaigns c WHERE c.id = campaign_recipients.campaign_id AND c.owner_user_id = :owner_id)'
            );
            $update->execute([
                ':message_id' => $messageId,
                ':expected_message_id' => $messageId,
                ':provider_message_id' => $providerMessageId,
                ':expected_provider_message_id' => $providerMessageId,
                ':job_id' => (int) $candidate['job_id'],
                ':campaign_id' => (int) ($candidate['campaign_id'] ?? 0),
                ':owner_id' => $ownerId,
            ]);
            if (!$this->campaignJobLinked((int) $candidate['job_id'], (int) ($candidate['campaign_id'] ?? 0), $ownerId, $messageId)) {
                return 0;
            }
        } else {
            return 0;
        }
        return $this->media->linkToMessage($ownerId, $messageId, $mediaIds);
    }

    private function scheduledJobLinked(int $jobId, int $ownerId, int $messageId): bool
    {
        $query = $this->pdo->prepare(
            'SELECT 1 FROM scheduled_messages WHERE id = :job_id AND owner_user_id = :owner_id AND message_id = :message_id LIMIT 1'
        );
        $query->execute([':job_id' => $jobId, ':owner_id' => $ownerId, ':message_id' => $messageId]);
        return $query->fetchColumn() !== false;
    }

    private function campaignJobLinked(int $jobId, int $campaignId, int $ownerId, int $messageId): bool
    {
        $query = $this->pdo->prepare(
            'SELECT 1 FROM campaign_recipients r JOIN campaigns c ON c.id = r.campaign_id
             WHERE r.id = :job_id AND r.campaign_id = :campaign_id AND c.owner_user_id = :owner_id
                AND r.message_id = :message_id LIMIT 1'
        );
        $query->execute([
            ':job_id' => $jobId,
            ':campaign_id' => $campaignId,
            ':owner_id' => $ownerId,
            ':message_id' => $messageId,
        ]);
        return $query->fetchColumn() !== false;
    }

    /** @param list<string> $recipients */
    private function decodeRecipients(string $json): array
    {
        $recipients = json_decode($json, true);
        if (!is_array($recipients) || !array_is_list($recipients)) {
            return [];
        }
        $normalized = [];
        foreach ($recipients as $candidate) {
            if (!is_string($candidate) || preg_match('/^\d{7,15}$/D', $candidate) !== 1) {
                return [];
            }
            $normalized[] = $candidate;
        }
        sort($normalized, SORT_STRING);
        return array_values(array_unique($normalized));
    }

    /** @return list<int> */
    private function decodeMediaIds(string $json): array
    {
        $ids = json_decode($json, true);
        if (!is_array($ids) || !array_is_list($ids)) {
            return [];
        }
        $valid = [];
        foreach ($ids as $candidate) {
            $id = filter_var($candidate, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) {
                return [];
            }
            $valid[] = (int) $id;
        }
        return array_values(array_unique($valid));
    }

    /** @return list<array{from:string,to:string}> */
    private function timeWindows(string $occurredAt, string $receivedAt): array
    {
        $windows = [];
        foreach ([$occurredAt, $receivedAt] as $value) {
            $timestamp = $this->parseTimestamp($value);
            if ($timestamp === null) {
                continue;
            }
            $window = [
                'from' => gmdate('Y-m-d\TH:i:s\Z', $timestamp - self::MATCH_WINDOW_SECONDS),
                'to' => gmdate('Y-m-d\TH:i:s\Z', $timestamp + self::MATCH_WINDOW_SECONDS),
            ];
            $key = $window['from'] . '|' . $window['to'];
            if (!isset($windows[$key])) {
                $windows[$key] = $window;
            }
        }
        return array_values($windows);
    }

    private function parseTimestamp(string $value): ?int
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > 64) {
            return null;
        }
        try {
            return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }
}
