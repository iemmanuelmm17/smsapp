<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use JsonException;
use PDO;
use SmsApp\NetSapiens\ProviderMediaFetcherInterface;
use SmsApp\Support\Crypto;
use Throwable;

/** Stores encrypted webhook events and applies them idempotently to the local cache. */
final class WebhookEventProcessor
{
    private readonly OutboundMediaLinker $outboundMediaLinker;
    private readonly ?ProviderMediaImporter $providerMediaImporter;

    public function __construct(
        private readonly PDO $pdo,
        private readonly Crypto $crypto,
        ?ProviderMediaFetcherInterface $providerMediaFetcher = null
    ) {
        $this->outboundMediaLinker = new OutboundMediaLinker($pdo);
        $this->providerMediaImporter = $providerMediaFetcher !== null
            ? new ProviderMediaImporter($pdo, $providerMediaFetcher)
            : null;
    }

    /** @param list<array<string, mixed>> $events @return array{accepted: int, duplicates: int} */
    public function enqueueBatch(array $subscription, array $events): array
    {
        $ownerId = (int) ($subscription['owner_user_id'] ?? 0);
        $subscriptionId = (int) ($subscription['id'] ?? 0);
        $model = (string) ($subscription['model'] ?? '');
        if ($ownerId < 1 || $subscriptionId < 1 || !in_array($model, ['message', 'messagesession'], true)) {
            throw new \InvalidArgumentException('A valid local subscription is required.');
        }

        $accepted = 0;
        $duplicates = 0;
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $this->pdo->beginTransaction();
        try {
            $insert = $this->pdo->prepare(
                'INSERT OR IGNORE INTO webhook_events
                    (model, dedupe_key, payload_ciphertext, status, attempts, received_at, owner_user_id, subscription_row_id)
                 VALUES (:model, :dedupe_key, :payload_ciphertext, \'queued\', 0, :received_at, :owner_user_id, :subscription_row_id)'
            );
            foreach ($events as $event) {
                if ($event === []) {
                    $duplicates++;
                    continue;
                }
                $encoded = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                if (strlen($encoded) > 1_048_576) {
                    throw new \InvalidArgumentException('A webhook event exceeded the accepted size.');
                }
                $insert->execute([
                    ':model' => $model,
                    ':dedupe_key' => hash('sha256', $ownerId . "\0" . $model . "\0" . $encoded),
                    ':payload_ciphertext' => $this->crypto->encrypt($encoded),
                    ':received_at' => $now,
                    ':owner_user_id' => $ownerId,
                    ':subscription_row_id' => $subscriptionId,
                ]);
                if ($insert->rowCount() === 1) {
                    $accepted++;
                } else {
                    $duplicates++;
                }
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        return ['accepted' => $accepted, 'duplicates' => $duplicates];
    }

    /** @return array{processed: int, ignored: int, failed: int} */
    public function processPending(?int $ownerId = null, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $stats = ['processed' => 0, 'ignored' => 0, 'failed' => 0];
        $mediaImportAttempts = 0;

        for ($count = 0; $count < $limit; $count++) {
            $eventId = null;
            try {
                $this->pdo->beginTransaction();
                $sql = 'SELECT id, model, payload_ciphertext, owner_user_id, subscription_row_id, received_at
                        FROM webhook_events WHERE status = \'queued\'';
                if ($ownerId !== null) {
                    $sql .= ' AND owner_user_id = :owner_user_id';
                }
                $sql .= ' ORDER BY id ASC LIMIT 1';
                $select = $this->pdo->prepare($sql);
                if ($ownerId !== null) {
                    $select->bindValue(':owner_user_id', $ownerId, PDO::PARAM_INT);
                }
                $select->execute();
                $row = $select->fetch();
                if (!is_array($row)) {
                    $this->pdo->commit();
                    break;
                }

                $eventId = (int) $row['id'];
                $claim = $this->pdo->prepare(
                    'UPDATE webhook_events SET status = \'processing\', attempts = attempts + 1, processing_at = :processing_at
                     WHERE id = :id AND status = \'queued\''
                );
                $claim->execute([':processing_at' => gmdate('Y-m-d\TH:i:s\Z'), ':id' => $eventId]);
                if ($claim->rowCount() !== 1) {
                    $this->pdo->commit();
                    continue;
                }

                $subscription = null;
                if ($row['subscription_row_id'] !== null) {
                    $subscriptionQuery = $this->pdo->prepare('SELECT * FROM ns_subscriptions WHERE id = :id LIMIT 1');
                    $subscriptionQuery->execute([':id' => (int) $row['subscription_row_id']]);
                    $candidate = $subscriptionQuery->fetch();
                    if (is_array($candidate)
                        && (int) ($candidate['owner_user_id'] ?? 0) === (int) ($row['owner_user_id'] ?? 0)) {
                        $subscription = $candidate;
                    }
                }

                $validPayload = false;
                $applied = false;
                $decoded = null;
                try {
                    $decoded = json_decode($this->crypto->decrypt((string) $row['payload_ciphertext']), true, 64, JSON_THROW_ON_ERROR);
                } catch (JsonException|\RuntimeException) {
                    // Invalid encrypted/JSON payloads are recorded as failed, but application
                    // errors must escape so the surrounding transaction rolls back atomically.
                }
                if (is_array($decoded) && !array_is_list($decoded)) {
                    $validPayload = true;
                    if ($subscription !== null
                        && (string) $subscription['model'] === (string) $row['model']
                        && (int) $subscription['owner_user_id'] === (int) $row['owner_user_id']) {
                        $applied = $this->applyEvent(
                            (string) $row['model'],
                            $decoded,
                            $subscription,
                            (string) $row['received_at']
                        );
                    }
                }

                $status = !$validPayload ? 'failed' : ($applied ? 'processed' : 'ignored');
                $errorCode = !$validPayload ? 'invalid_encrypted_event' : ($applied ? null : 'event_not_applicable');
                $finish = $this->pdo->prepare(
                    'UPDATE webhook_events SET status = :status, processed_at = :processed_at,
                        processing_at = NULL, last_error_code = :last_error_code WHERE id = :id'
                );
                $finish->execute([
                    ':status' => $status,
                    ':processed_at' => gmdate('Y-m-d\TH:i:s\Z'),
                    ':last_error_code' => $errorCode,
                    ':id' => $eventId,
                ]);
                $this->pdo->commit();
                if ($status === 'processed') {
                    $stats['processed']++;
                    if ((string) ($row['model'] ?? '') === 'message'
                        && is_array($decoded) && !array_is_list($decoded)
                        && $this->providerMediaImporter !== null) {
                        try {
                            $this->providerMediaImporter->importForMessage(
                                (int) ($row['owner_user_id'] ?? 0),
                                $decoded,
                                $mediaImportAttempts
                            );
                        } catch (Throwable) {
                            // A media preview is best-effort and cannot undo a processed webhook.
                        }
                    }
                } elseif ($status === 'ignored') {
                    $stats['ignored']++;
                } else {
                    $stats['failed']++;
                }
            } catch (Throwable $exception) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                if ($eventId === null) {
                    throw $exception;
                }
                $failed = $this->pdo->prepare(
                    'UPDATE webhook_events SET status = \'failed\', attempts = attempts + 1, processed_at = :processed_at,
                        processing_at = NULL, last_error_code = \'processing_error\' WHERE id = :id AND status IN (\'queued\', \'processing\')'
                );
                $failed->execute([':processed_at' => gmdate('Y-m-d\TH:i:s\Z'), ':id' => $eventId]);
                $stats['failed']++;
            }
        }

        return $stats;
    }

    /** Apply a provider snapshot directly during bounded reconciliation. */
    public function applyReconciledSession(int $ownerId, array $link, array $payload, string $syncedAt): bool
    {
        return $this->inTransaction(fn (): bool => $this->applySessionSnapshot($ownerId, $link, $payload, $syncedAt));
    }

    /** Apply a provider message directly during bounded reconciliation. */
    public function applyReconciledMessage(int $ownerId, array $link, array $payload, string $syncedAt): bool
    {
        return $this->inTransaction(fn (): bool => $this->applyMessageSnapshot($ownerId, $link, $payload, $syncedAt, 'reconcile'));
    }

    private function applyEvent(string $model, array $payload, array $subscription, string $receivedAt): bool
    {
        $ownerId = (int) $subscription['owner_user_id'];
        $linkStatement = $this->pdo->prepare('SELECT ns_user, ns_domain FROM user_ns_links WHERE user_id = :user_id LIMIT 1');
        $linkStatement->execute([':user_id' => $ownerId]);
        $link = $linkStatement->fetch();
        if (!is_array($link)
            || strcasecmp((string) $link['ns_domain'], (string) $subscription['subscription_domain']) !== 0
            || strcasecmp((string) $link['ns_user'], (string) $subscription['subscription_user']) !== 0
            || !$this->matchesScope($payload, $link)) {
            return false;
        }

        return $model === 'messagesession'
            ? $this->applySessionSnapshot($ownerId, $link, $payload, $receivedAt)
            : $this->applyMessageSnapshot($ownerId, $link, $payload, $receivedAt);
    }

    private function applySessionSnapshot(int $ownerId, array $link, array $payload, string $syncedAt): bool
    {
        if ($ownerId < 1 || !$this->matchesScope($payload, $link)) {
            return false;
        }
        $sessionId = $this->firstText($payload, ['messagesession-id', 'messagesession_id', 'session-id', 'session_id', 'messagesession']);
        if ($sessionId === '' || strlen($sessionId) > 255) {
            return false;
        }
        $now = $this->timestamp($syncedAt);
        if ($this->isDeleted($payload)) {
            $delete = $this->pdo->prepare(
                'UPDATE sessions_cache SET remote_deleted_at = :deleted_at, updated_at = :updated_at
                 WHERE owner_user_id = :owner_user_id AND session_id = :session_id'
            );
            $delete->execute([
                ':deleted_at' => $now,
                ':updated_at' => $now,
                ':owner_user_id' => $ownerId,
                ':session_id' => $sessionId,
            ]);
            return true;
        }

        $get = fn (array $keys, int $max = 1024): string => $this->firstText($payload, $keys, $max);
        $lastTimestamp = $this->nullableText($get(['messagesession-last-timestamp', 'messagesession-last-datetime', 'last_timestamp', 'timestamp'], 64));
        $startTimestamp = $this->nullableText($get(['messagesession-start-timestamp', 'messagesession-start-datetime', 'start_timestamp'], 64));
        $lastMediaSize = $this->nonNegativeInt($this->firstScalar($payload, ['messagesession-last-media-size', 'last_mesg_media_size']));
        $lastUpdate = $this->nullableInt($this->firstScalar($payload, ['messagesession-last-update-sec', 'last_update_sec']));
        $pickup = $this->nullableInt($this->firstScalar($payload, ['messagesession-last-agent-pickup-sec', 'last_agent_pickup_sec']));

        $statement = $this->pdo->prepare(
            'INSERT INTO sessions_cache (
                owner_user_id, ns_domain, session_id, remote, smsani, last_timestamp, start_timestamp,
                last_mesg, last_sender, last_status, muted, last_email, rx_hostname, term_queue,
                queue_status, queue_session_id, agent_start_timestamp, last_mesg_type, last_mesg_media_type,
                last_mesg_media_size, session_type, session_name, participants, last_update_sec,
                last_agent_pickup_sec, remote_deleted_at, synced_at, created_at, updated_at
             ) VALUES (
                :owner_user_id, :ns_domain, :session_id, :remote, :smsani, :last_timestamp, :start_timestamp,
                :last_mesg, :last_sender, :last_status, :muted, :last_email, :rx_hostname, :term_queue,
                :queue_status, :queue_session_id, :agent_start_timestamp, :last_mesg_type, :last_mesg_media_type,
                :last_mesg_media_size, :session_type, :session_name, :participants, :last_update_sec,
                :last_agent_pickup_sec, NULL, :synced_at, :created_at, :updated_at
             ) ON CONFLICT(owner_user_id, session_id) DO UPDATE SET
                ns_domain = excluded.ns_domain,
                remote = CASE WHEN excluded.remote <> \'\' THEN excluded.remote ELSE sessions_cache.remote END,
                smsani = CASE WHEN excluded.smsani <> \'\' THEN excluded.smsani ELSE sessions_cache.smsani END,
                last_timestamp = CASE WHEN excluded.last_timestamp IS NOT NULL
                    AND (sessions_cache.last_timestamp IS NULL OR COALESCE(julianday(excluded.last_timestamp), 0) >= COALESCE(julianday(sessions_cache.last_timestamp), 0))
                    THEN excluded.last_timestamp ELSE sessions_cache.last_timestamp END,
                start_timestamp = COALESCE(sessions_cache.start_timestamp, excluded.start_timestamp),
                last_mesg = CASE WHEN (excluded.last_timestamp IS NULL OR sessions_cache.last_timestamp IS NULL
                    OR COALESCE(julianday(excluded.last_timestamp), 0) >= COALESCE(julianday(sessions_cache.last_timestamp), 0)) AND excluded.last_mesg <> \'\'
                    THEN excluded.last_mesg ELSE sessions_cache.last_mesg END,
                last_sender = CASE WHEN (excluded.last_timestamp IS NULL OR sessions_cache.last_timestamp IS NULL
                    OR COALESCE(julianday(excluded.last_timestamp), 0) >= COALESCE(julianday(sessions_cache.last_timestamp), 0)) AND excluded.last_sender <> \'\'
                    THEN excluded.last_sender ELSE sessions_cache.last_sender END,
                last_status = CASE WHEN (excluded.last_timestamp IS NULL OR sessions_cache.last_timestamp IS NULL
                    OR COALESCE(julianday(excluded.last_timestamp), 0) >= COALESCE(julianday(sessions_cache.last_timestamp), 0)) AND excluded.last_status <> \'\'
                    THEN excluded.last_status ELSE sessions_cache.last_status END,
                local_read_status = CASE WHEN (excluded.last_timestamp IS NULL OR sessions_cache.last_timestamp IS NULL
                    OR COALESCE(julianday(excluded.last_timestamp), 0) >= COALESCE(julianday(sessions_cache.last_timestamp), 0)) AND excluded.last_status <> \'\'
                    THEN NULL ELSE sessions_cache.local_read_status END,
                muted = CASE WHEN excluded.muted <> \'\' THEN excluded.muted ELSE sessions_cache.muted END,
                last_email = CASE WHEN excluded.last_email <> \'\' THEN excluded.last_email ELSE sessions_cache.last_email END,
                rx_hostname = CASE WHEN excluded.rx_hostname <> \'\' THEN excluded.rx_hostname ELSE sessions_cache.rx_hostname END,
                term_queue = COALESCE(excluded.term_queue, sessions_cache.term_queue),
                queue_status = COALESCE(excluded.queue_status, sessions_cache.queue_status),
                queue_session_id = COALESCE(excluded.queue_session_id, sessions_cache.queue_session_id),
                agent_start_timestamp = COALESCE(excluded.agent_start_timestamp, sessions_cache.agent_start_timestamp),
                last_mesg_type = CASE WHEN excluded.last_mesg_type <> \'\' THEN excluded.last_mesg_type ELSE sessions_cache.last_mesg_type END,
                last_mesg_media_type = CASE WHEN excluded.last_mesg_media_type <> \'\' THEN excluded.last_mesg_media_type ELSE sessions_cache.last_mesg_media_type END,
                last_mesg_media_size = CASE WHEN excluded.last_mesg_media_size > 0 THEN excluded.last_mesg_media_size ELSE sessions_cache.last_mesg_media_size END,
                session_type = CASE WHEN excluded.session_type <> \'\' THEN excluded.session_type ELSE sessions_cache.session_type END,
                session_name = CASE WHEN excluded.session_name <> \'\' THEN excluded.session_name ELSE sessions_cache.session_name END,
                participants = CASE WHEN excluded.participants <> \'\' THEN excluded.participants ELSE sessions_cache.participants END,
                last_update_sec = COALESCE(excluded.last_update_sec, sessions_cache.last_update_sec),
                last_agent_pickup_sec = COALESCE(excluded.last_agent_pickup_sec, sessions_cache.last_agent_pickup_sec),
                remote_deleted_at = NULL,
                synced_at = excluded.synced_at,
                updated_at = excluded.updated_at'
        );
        $statement->execute([
            ':owner_user_id' => $ownerId,
            ':ns_domain' => $this->firstText($payload, ['domain', 'messagesession-domain'], 255) ?: (string) $link['ns_domain'],
            ':session_id' => $sessionId,
            ':remote' => $get(['messagesession-remote', 'remote'], 2048),
            ':smsani' => $get(['messagesession-sms-number', 'messagesession_sms_number', 'messagesession-smsani', 'messagesession_smsani', 'sms-number', 'smsani'], 255),
            ':last_timestamp' => $lastTimestamp,
            ':start_timestamp' => $startTimestamp,
            ':last_mesg' => $get(['messagesession-last-message', 'last_mesg', 'text'], 65535),
            ':last_sender' => $get(['messagesession-last-sender', 'last_sender', 'from-user-id', 'from-number'], 512),
            ':last_status' => $this->normalizeSessionStatus($get(['messagesession-last-status', 'last_status', 'status'], 80)),
            ':muted' => $get(['messagesession-muted', 'muted'], 8) ?: 'no',
            ':last_email' => $get(['messagesession-last-email-reminder-timestamp', 'messagesession-last-email-reminder-datetime', 'last_email'], 64),
            ':rx_hostname' => $get(['messagesession-reciever-hostname', 'messagesession-receiver-hostname', 'rx_hostname'], 255),
            ':term_queue' => $this->nullableText($get(['messagesession-queue-termination', 'term_queue'], 255)),
            ':queue_status' => $this->nullableText($get(['messagesession-queue-status', 'queue_status'], 128)),
            ':queue_session_id' => $this->nullableText($get(['messagesession-queue-session-id', 'queue_session_id'], 255)),
            ':agent_start_timestamp' => $this->nullableText($get(['messagesession-agent-start-timestamp', 'messagesession-agent-start-datetime', 'agent_start_timestamp'], 64)),
            ':last_mesg_type' => $get(['messagesession-last-type', 'last_mesg_type', 'type'], 64) ?: 'sms',
            ':last_mesg_media_type' => $get(['messagesession-last-media-type', 'last_mesg_media_type', 'media-type'], 255),
            ':last_mesg_media_size' => $lastMediaSize,
            ':session_type' => $get(['messagesession-type', 'session_type'], 64) ?: 'sms',
            ':session_name' => $get(['messagesession-name', 'session_name'], 255),
            ':participants' => $get(['messagesession-participants', 'participants'], 4096),
            ':last_update_sec' => $lastUpdate,
            ':last_agent_pickup_sec' => $pickup,
            ':synced_at' => $now,
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
        return true;
    }

    private function applyMessageSnapshot(int $ownerId, array $link, array $payload, string $receivedAt, string $source = 'netsapiens'): bool
    {
        if ($ownerId < 1 || !$this->matchesScope($payload, $link)) {
            return false;
        }
        $messageId = $this->firstText($payload, ['id', 'message-id', 'message_id'], 255);
        $sessionId = $this->firstText($payload, ['messagesession-id', 'messagesession_id', 'session-id', 'session_id'], 255);
        if ($messageId === '' || $sessionId === '') {
            return false;
        }

        $timestamp = $this->firstText($payload, ['timestamp', 'message-timestamp', 'occurred_at'], 64);
        $occurredAt = $timestamp !== '' ? $timestamp : $this->timestamp($receivedAt);
        $rawType = $this->firstText($payload, ['type', 'message-type'], 64);
        $type = $rawType !== '' ? $rawType : 'sms';
        $text = $this->firstText($payload, ['text', 'message'], 65535);
        $fromUser = $this->firstText($payload, ['from-user-id', 'from_user_id'], 512);
        $fromNumber = $this->firstText($payload, ['from-number', 'from_number'], 255);
        $toNumber = $this->firstText($payload, ['terminating-number', 'terminating_number', 'dialed', 'to-number', 'to_number'], 255);
        $direction = $this->messageDirection($payload, $link, $fromUser);
        $directionSupplied = $direction !== null;
        $direction ??= 'inbound';
        if ($direction === 'inbound' && $toNumber === '') {
            $toNumber = $this->firstText($payload, ['messagesession-sms-number', 'sms-number'], 255);
        }
        if ($direction === 'outbound' && $fromNumber === '' && $fromUser !== '') {
            $fromNumber = $fromUser;
        }
        if ($direction === 'inbound' && $fromNumber === '' && $fromUser !== '') {
            $fromNumber = $fromUser;
        }

        $statusRaw = $this->firstText($payload, ['status', 'message-status', 'message_status', 'delivery-status', 'delivery_status'], 128);
        $status = $this->normalizeMessageStatus($statusRaw);
        $mediaType = $this->firstText($payload, ['media-type', 'media_type'], 255);
        $mediaSize = $this->nonNegativeInt($this->firstScalar($payload, ['media-size', 'media_size']));
        $providerErrorCode = $this->nullableText($this->firstText($payload, ['error-code', 'error_code', 'provider-error-code'], 100));
        $providerErrorMessage = $this->nullableText($this->firstText($payload, ['error-message', 'error_message', 'provider-error-message'], 1024));
        $deletedAt = $this->nullableText($this->firstText($payload, ['deleted-timestamp', 'deleted_timestamp'], 64));
        $timestampNow = $this->timestamp($receivedAt);
        $existing = $this->pdo->prepare('SELECT owner_user_id, session_id FROM messages WHERE ns_message_id = :id LIMIT 1');
        $existing->execute([':id' => $messageId]);
        $existingRow = $existing->fetch();
        if (is_array($existingRow)
            && ((int) $existingRow['owner_user_id'] !== $ownerId || (string) $existingRow['session_id'] !== $sessionId)) {
            return false;
        }
        $isNewMessage = !is_array($existingRow);

        $sessionPayload = $payload;
        unset($sessionPayload['status'], $sessionPayload['message-status']);
        $sessionPayload['messagesession-id'] = $sessionId;
        $sessionPayload['domain'] ??= (string) $link['ns_domain'];
        $sessionPayload['user'] ??= (string) $link['ns_user'];
        $sessionPayload['messagesession-last-timestamp'] ??= $occurredAt;
        $sessionPayload['messagesession-last-message'] ??= $text;
        $sessionPayload['messagesession-last-sender'] ??= $fromUser !== '' ? $fromUser : $fromNumber;
        $sessionPayload['messagesession-last-type'] ??= $type;
        $sessionPayload['messagesession-last-media-type'] ??= $mediaType;
        $sessionPayload['messagesession-last-media-size'] ??= $mediaSize;
        if (!$this->applySessionSnapshot($ownerId, $link, $sessionPayload, $timestampNow)) {
            return false;
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO messages (
                owner_user_id, session_id, ns_message_id, direction, type, status_raw, status, text,
                from_num, to_num, provider_error_code, provider_error_message, media_type, media_size,
                occurred_at, deleted_at, source, status_updated_at, created_at, updated_at
             ) VALUES (
                :owner_user_id, :session_id, :ns_message_id, :direction, :type, :status_raw, :status, :text,
                :from_num, :to_num, :provider_error_code, :provider_error_message, :media_type, :media_size,
                :occurred_at, :deleted_at, :source, :status_updated_at, :created_at, :updated_at
             ) ON CONFLICT(ns_message_id) DO UPDATE SET
                direction = CASE WHEN :direction_supplied = 1 THEN excluded.direction ELSE messages.direction END,
                type = CASE WHEN :type_supplied = 1 THEN excluded.type ELSE messages.type END,
                status_raw = CASE WHEN excluded.status_raw <> \'\' AND excluded.status_updated_at >= COALESCE(messages.status_updated_at, \'\') THEN excluded.status_raw ELSE messages.status_raw END,
                status = CASE WHEN excluded.status_raw <> \'\' AND excluded.status_updated_at >= COALESCE(messages.status_updated_at, \'\') THEN excluded.status ELSE messages.status END,
                status_updated_at = CASE WHEN excluded.status_raw <> \'\' AND excluded.status_updated_at >= COALESCE(messages.status_updated_at, \'\') THEN excluded.status_updated_at ELSE messages.status_updated_at END,
                text = CASE WHEN excluded.text <> \'\' THEN excluded.text ELSE messages.text END,
                from_num = CASE WHEN excluded.from_num <> \'\' THEN excluded.from_num ELSE messages.from_num END,
                to_num = CASE WHEN excluded.to_num <> \'\' THEN excluded.to_num ELSE messages.to_num END,
                provider_error_code = COALESCE(excluded.provider_error_code, messages.provider_error_code),
                provider_error_message = COALESCE(excluded.provider_error_message, messages.provider_error_message),
                media_type = CASE WHEN excluded.media_type <> \'\' THEN excluded.media_type ELSE messages.media_type END,
                media_size = CASE WHEN excluded.media_size > 0 THEN excluded.media_size ELSE messages.media_size END,
                occurred_at = CASE WHEN excluded.occurred_at < messages.occurred_at THEN excluded.occurred_at ELSE messages.occurred_at END,
                deleted_at = COALESCE(excluded.deleted_at, messages.deleted_at),
                source = excluded.source,
                updated_at = excluded.updated_at
             WHERE messages.owner_user_id = excluded.owner_user_id AND messages.session_id = excluded.session_id'
        );
        $statement->execute([
            ':owner_user_id' => $ownerId,
            ':session_id' => $sessionId,
            ':ns_message_id' => $messageId,
            ':direction' => $direction,
            ':direction_supplied' => $directionSupplied ? 1 : 0,
            ':type' => $type,
            ':type_supplied' => $rawType !== '' ? 1 : 0,
            ':status_raw' => $statusRaw,
            ':status' => $status,
            ':text' => $text,
            ':from_num' => $fromNumber,
            ':to_num' => $toNumber,
            ':provider_error_code' => $providerErrorCode,
            ':provider_error_message' => $providerErrorMessage,
            ':media_type' => $mediaType,
            ':media_size' => $mediaSize,
            ':occurred_at' => $occurredAt,
            ':deleted_at' => $deletedAt,
            ':source' => $source,
            ':status_updated_at' => $timestampNow,
            ':created_at' => $timestampNow,
            ':updated_at' => $timestampNow,
        ]);
        $isMms = strtolower(trim($type)) === 'mms'
            || str_starts_with(strtolower(trim($mediaType)), 'image/');
        if ($direction === 'outbound' && $isMms) {
            $localMessage = $this->pdo->prepare(
                'SELECT id FROM messages WHERE owner_user_id = :owner AND ns_message_id = :message AND session_id = :session LIMIT 1'
            );
            $localMessage->execute([':owner' => $ownerId, ':message' => $messageId, ':session' => $sessionId]);
            $localMessageId = $localMessage->fetchColumn();
            if ($localMessageId !== false) {
                $this->outboundMediaLinker->linkFromWebhook(
                    $ownerId,
                    (int) $localMessageId,
                    $messageId,
                    $sessionId,
                    $fromNumber,
                    $toNumber,
                    $text,
                    $occurredAt,
                    $receivedAt,
                    $isMms
                );
            }
        }
        if ($source === 'netsapiens' && $isNewMessage && $direction === 'inbound' && $directionSupplied) {
            // A genuinely new inbound event resets a local read override, but an old
            // backfilled event must not make a newer conversation unread again.
            $markUnread = $this->pdo->prepare(
                "UPDATE sessions_cache SET last_status = 'unread', local_read_status = NULL
                 WHERE owner_user_id = :owner AND session_id = :session
                   AND (last_timestamp IS NULL OR COALESCE(julianday(:occurred), 0) >= COALESCE(julianday(last_timestamp), 0))"
            );
            $markUnread->execute([':owner' => $ownerId, ':session' => $sessionId, ':occurred' => $occurredAt]);
        }
        if ($source === 'netsapiens') {
            $inbound = $this->pdo->prepare(
                "SELECT id FROM messages WHERE owner_user_id = :owner AND ns_message_id = :message AND direction = 'inbound' LIMIT 1"
            );
            $inbound->execute([':owner' => $ownerId, ':message' => $messageId]);
            $localMessageId = $inbound->fetchColumn();
            if ($localMessageId !== false) {
                (new InboundAutomationService($this->pdo))->processMessage($ownerId, (int) $localMessageId, $timestampNow);
                if ($isNewMessage && $direction === 'inbound' && $directionSupplied) {
                    (new NotificationService($this->pdo))->queueForInbound($ownerId, (int) $localMessageId);
                }
            }
        }
        return true;
    }

    private function matchesScope(array $payload, array $link): bool
    {
        $domain = $this->firstText($payload, ['domain', 'messagesession-domain'], 255);
        $user = $this->firstText($payload, ['user', 'messagesession-user'], 255);
        if ($user !== '' && str_contains($user, '@')) {
            [$userName, $userDomain] = explode('@', $user, 2);
            if ($userName === '' || $userDomain === '') {
                return false;
            }
            if ($domain === '') {
                $domain = $userDomain;
            } elseif (strcasecmp($domain, $userDomain) !== 0) {
                return false;
            }
            $user = $userName;
        }
        return ($domain === '' || strcasecmp($domain, (string) $link['ns_domain']) === 0)
            && ($user === '' || strcasecmp($user, (string) $link['ns_user']) === 0);
    }

    private function isDeleted(array $payload): bool
    {
        foreach (['remove', 'delete', 'deleted', 'messagesession-remove', 'messagesession-delete', 'messagesession-deleted', 'status', 'messagesession-status'] as $key) {
            $value = strtolower($this->firstText($payload, [$key], 32));
            if (in_array($value, ['yes', 'true', '1', 'deleted', 'delete', 'removed'], true)) {
                return true;
            }
        }
        return $this->firstText($payload, ['deleted-timestamp', 'deleted_timestamp', 'delete-timestamp', 'deleted_at'], 64) !== '';
    }

    private function messageDirection(array $payload, array $link, string $fromUser): ?string
    {
        $raw = strtolower($this->firstText($payload, ['direction'], 32));
        if (in_array($raw, ['in', 'inbound', 'term', 'terminating', 'received'], true)) {
            return 'inbound';
        }
        if (in_array($raw, ['out', 'outbound', 'orig', 'originating', 'sent'], true)) {
            return 'outbound';
        }
        if ($fromUser === '') {
            return null;
        }
        $identity = strtolower((string) $link['ns_user'] . '@' . (string) $link['ns_domain']);
        foreach (explode(',', strtolower($fromUser)) as $sender) {
            $sender = trim($sender);
            if ($sender === $identity || $sender === strtolower((string) $link['ns_user'])) {
                return 'outbound';
            }
        }
        return 'inbound';
    }

    private function normalizeMessageStatus(string $status): string
    {
        $normalized = strtolower(trim($status));
        return match ($normalized) {
            'queued', 'pending', 'accepted', 'created' => 'queued',
            'sending', 'in-progress', 'in_progress', 'processing' => 'sending',
            'sent', 'submitted', 'originate', 'originated' => 'sent',
            'delivered', 'complete', 'completed', 'success', 'successful', 'delivery-complete', 'delivery_complete' => 'delivered',
            'read', 'seen' => 'read',
            'unread' => 'unread',
            'received' => 'received',
            'failed', 'failure', 'error', 'undelivered', 'un-delivered', 'rejected', 'delivery-failed', 'delivery_failed' => 'failed',
            default => $normalized === '' ? 'unknown' : substr($normalized, 0, 64),
        };
    }

    private function normalizeSessionStatus(string $status): string
    {
        $status = strtolower(trim($status));
        return $status === '' ? '' : substr($status, 0, 80);
    }

    private function firstText(array $payload, array $keys, int $maximum = 1024): string
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $payload) || !is_scalar($payload[$key])) {
                continue;
            }
            return substr(trim((string) $payload[$key]), 0, $maximum);
        }
        return '';
    }

    private function firstScalar(array $payload, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $payload) && is_scalar($payload[$key])) {
                return $payload[$key];
            }
        }
        return null;
    }

    private function nullableText(string $value): ?string
    {
        return $value === '' ? null : $value;
    }

    private function nullableInt(mixed $value): ?int
    {
        if (!is_scalar($value) || $value === '') {
            return null;
        }
        $validated = filter_var((string) $value, FILTER_VALIDATE_INT);
        return $validated === false ? null : (int) $validated;
    }

    private function nonNegativeInt(mixed $value): int
    {
        $number = $this->nullableInt($value);
        return $number === null ? 0 : max(0, min(2_147_483_647, $number));
    }

    private function timestamp(string $value): string
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > 64) {
            return gmdate('Y-m-d\TH:i:s\Z');
        }
        return $value;
    }

    private function inTransaction(callable $operation): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $operation();
            $this->pdo->commit();
            return $result;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }
}
