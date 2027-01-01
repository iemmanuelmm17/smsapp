<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use SmsApp\Support\HttpException;
use Throwable;

final class OutboundService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly MediaStorage $media,
        private readonly QuietHours $quietHours = new QuietHours()
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function senderNumbers(int $ownerId): array
    {
        return (new SenderAccess($this->pdo))->assignedNumbers($ownerId);
    }

    /** @return array{quiet_hours_enabled: int, quiet_hours_start: string, quiet_hours_end: string, timezone: string} */
    public function preferences(int $ownerId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT quiet_hours_enabled, quiet_hours_start, quiet_hours_end, timezone
             FROM messaging_preferences WHERE owner_user_id = :owner_id LIMIT 1'
        );
        $statement->execute([':owner_id' => $ownerId]);
        $preferences = $statement->fetch();
        if (is_array($preferences)) {
            return [
                'quiet_hours_enabled' => (int) $preferences['quiet_hours_enabled'],
                'quiet_hours_start' => (string) $preferences['quiet_hours_start'],
                'quiet_hours_end' => (string) $preferences['quiet_hours_end'],
                'timezone' => (string) $preferences['timezone'],
            ];
        }
        $timezoneQuery = $this->pdo->prepare('SELECT timezone FROM users WHERE id = :owner_id LIMIT 1');
        $timezoneQuery->execute([':owner_id' => $ownerId]);
        $timezone = $timezoneQuery->fetchColumn();
        return [
            'quiet_hours_enabled' => 0,
            'quiet_hours_start' => '21:00',
            'quiet_hours_end' => '08:00',
            'timezone' => is_string($timezone) && $timezone !== '' ? $timezone : 'UTC',
        ];
    }

    public function savePreferences(int $ownerId, bool $enabled, string $start, string $end, string $timezone): void
    {
        if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $start) !== 1
            || preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $end) !== 1
            || $start === $end) {
            throw new HttpException(422, 'invalid_quiet_hours', 'Choose two different valid quiet-hour times.');
        }
        $this->assertTimezone($timezone);
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $statement = $this->pdo->prepare(
            'INSERT INTO messaging_preferences (owner_user_id, quiet_hours_enabled, quiet_hours_start, quiet_hours_end, timezone, updated_at)
             VALUES (:owner_id, :enabled, :start, :end, :timezone, :updated_at)
             ON CONFLICT(owner_user_id) DO UPDATE SET quiet_hours_enabled = excluded.quiet_hours_enabled,
                quiet_hours_start = excluded.quiet_hours_start, quiet_hours_end = excluded.quiet_hours_end,
                timezone = excluded.timezone, updated_at = excluded.updated_at'
        );
        $statement->execute([
            ':owner_id' => $ownerId,
            ':enabled' => $enabled ? 1 : 0,
            ':start' => $start,
            ':end' => $end,
            ':timezone' => $timezone,
            ':updated_at' => $now,
        ]);
    }

    public function recordConsent(
        int $ownerId,
        string $smsNumber,
        string $remoteNumber,
        string $status,
        string $source,
        string $consentText,
        string $sourceIp
    ): void {
        $smsNumber = PhoneNumber::normalize($smsNumber);
        $remoteNumber = PhoneNumber::normalize($remoteNumber);
        $this->assertSender($ownerId, $smsNumber);
        if (!in_array($status, ['opted_in', 'opted_out', 'revoked'], true)) {
            throw new HttpException(422, 'invalid_consent_status', 'Choose a valid consent status.');
        }
        $source = trim($source);
        $consentText = trim($consentText);
        if (strlen($source) < 2 || strlen($source) > 100 || strlen($consentText) > 1000
            || ($status === 'opted_in' && strlen($consentText) < 8)) {
            throw new HttpException(422, 'invalid_consent_evidence', 'Provide the consent source and, for opt-in, a short note describing the recorded permission.');
        }

        $now = self::utcNow();
        $this->pdo->beginTransaction();
        try {
            // Recheck within the write transaction; a concurrent revocation
            // must not be hidden by the earlier validation snapshot.
            $this->assertSender($ownerId, $smsNumber);
            $log = $this->pdo->prepare(
                'INSERT INTO consent_log (owner_user_id, sms_number, remote_number, consent_status, source, consent_text,
                    source_ip_hash, occurred_at, retained_until)
                 VALUES (:owner_id, :sms_number, :remote_number, :status, :source, :consent_text, :ip_hash, :occurred_at, :retained_until)'
            );
            $log->execute([
                ':owner_id' => $ownerId,
                ':sms_number' => $smsNumber,
                ':remote_number' => $remoteNumber,
                ':status' => $status,
                ':source' => $source,
                ':consent_text' => $consentText,
                ':ip_hash' => $sourceIp !== '' ? hash('sha256', $sourceIp) : null,
                ':occurred_at' => $now,
                ':retained_until' => (new DateTimeImmutable($now))->modify('+5 years')->format('Y-m-d\TH:i:s\Z'),
            ]);

            if ($status === 'opted_in') {
                $optOut = $this->pdo->prepare(
                    'INSERT INTO opt_outs (owner_user_id, sms_number, remote_number, source, opted_out_at, opted_in_at, created_at, updated_at)
                     VALUES (:owner_id, :sms_number, :remote_number, :source, :epoch, :now, :created_at, :updated_at)
                     ON CONFLICT(owner_user_id, sms_number, remote_number) DO UPDATE SET
                        source = excluded.source, opted_in_at = excluded.opted_in_at, updated_at = excluded.updated_at'
                );
                $optOut->execute([
                    ':owner_id' => $ownerId,
                    ':sms_number' => $smsNumber,
                    ':remote_number' => $remoteNumber,
                    ':source' => $source,
                    ':epoch' => '1970-01-01T00:00:00Z',
                    ':now' => $now,
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]);
            } else {
                $optOut = $this->pdo->prepare(
                    'INSERT INTO opt_outs (owner_user_id, sms_number, remote_number, source, opted_out_at, opted_in_at, created_at, updated_at)
                     VALUES (:owner_id, :sms_number, :remote_number, :source, :now, NULL, :created_at, :updated_at)
                     ON CONFLICT(owner_user_id, sms_number, remote_number) DO UPDATE SET
                        source = excluded.source, opted_out_at = excluded.opted_out_at, opted_in_at = NULL, updated_at = excluded.updated_at'
                );
                $optOut->execute([
                    ':owner_id' => $ownerId,
                    ':sms_number' => $smsNumber,
                    ':remote_number' => $remoteNumber,
                    ':source' => $source,
                    ':now' => $now,
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]);
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @param list<string> $recipients
     *  @return array{id:int, scheduled_at:string, local_time:string, timezone:string,
     *      message_type:string, recipient_count:int, depends_on_id:?int, parts:list<array{id:int, scheduled_at:string,
     *      local_time:string, timezone:string, message_type:string, recipient_count:int, depends_on_id:?int}>}
     */
    public function createScheduledMessage(
        int $ownerId,
        string $smsNumber,
        array $recipients,
        string $body,
        ?int $mediaId,
        ?string $sessionId,
        string $scheduledLocal,
        array $preferences,
        ?int $initiatorUserId = null
    ): array {
        // Today the authenticated sender owns their queue. Do not infer attribution
        // for automated or legacy callers, or accept a different user as sender.
        if ($initiatorUserId !== null && $initiatorUserId !== $ownerId) {
            throw new HttpException(403, 'invalid_message_initiator', 'The message sender could not be verified.');
        }
        $smsNumber = PhoneNumber::normalize($smsNumber);
        $sender = $this->assertSender($ownerId, $smsNumber);
        $recipients = $this->normalizeRecipients($recipients, 100);
        $body = trim($body);
        if ($body !== '' || $mediaId === null) {
            $body = $this->validateBody($body);
        }
        $this->assertNotOptedOut($ownerId, $smsNumber, $recipients);
        $this->validateAttachment($ownerId, $mediaId);
        $sessionId = $this->validateSession($ownerId, $sender, $recipients, $sessionId);

        // NetSapiens accepts media-only MMS requests. If the composer also has text,
        // persist two independently claimable jobs so neither provider POST combines it.
        $parts = [];
        if ($mediaId !== null) {
            $parts[] = ['body' => '', 'media_id' => $mediaId, 'depends_on_part' => null];
            if ($body !== '') {
                // The SMS must not be claimed until the MMS request has reached a
                // terminal state, even if the browser and queue worker race.
                $parts[] = ['body' => $body, 'media_id' => null, 'depends_on_part' => 0];
            }
        } else {
            $parts[] = ['body' => $body, 'media_id' => null, 'depends_on_part' => null];
        }

        $scheduled = $this->resolveSchedule($scheduledLocal, $preferences);
        $now = self::utcNow();
        $recipientsJson = json_encode($recipients, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $insert = $this->pdo->prepare(
            'INSERT INTO scheduled_messages (owner_user_id, sms_number, recipient_number, body, attachment_ids_json,
                scheduled_at, timezone, status, attempts, max_lateness_seconds, created_at, updated_at,
                message_type, recipients_json, session_id, idempotency_key, max_attempts, depends_on_id,
                initiated_by_user_id, initiated_by_username)
             VALUES (:owner_id, :sms_number, :recipient_number, :body, :attachment_ids, :scheduled_at, :timezone,
                \'queued\', 0, 86400, :created_at, :updated_at, :message_type, :recipients_json, :session_id,
                :idempotency_key, 5, :depends_on_id, :initiator_id, :initiator_username)'
        );
        $createdParts = [];
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $currentSender = $this->assertSender($ownerId, $smsNumber);
            if ($currentSender['ns_domain'] !== $sender['ns_domain'] || $currentSender['owner_ns_user'] !== $sender['owner_ns_user']) {
                throw new HttpException(409, 'sender_identity_changed', 'The sender identity changed. Please start again.');
            }
            $initiatorName = null;
            if ($initiatorUserId !== null) {
                $initiator = $this->pdo->prepare("SELECT username FROM users WHERE id = :id AND status = 'active'");
                $initiator->execute([':id' => $initiatorUserId]);
                $initiatorName = $initiator->fetchColumn();
                if (!is_string($initiatorName) || $initiatorName === '') {
                    throw new HttpException(403, 'invalid_message_initiator', 'The message sender could not be verified.');
                }
            }
            foreach ($parts as $part) {
                $partMediaId = $part['media_id'];
                $messageType = $partMediaId === null ? 'sms' : 'mms';
                $dependencyPart = $part['depends_on_part'];
                $dependsOnId = $dependencyPart === null ? null : (int) $createdParts[(int) $dependencyPart]['id'];
                $insert->execute([
                    ':owner_id' => $ownerId,
                    ':sms_number' => $smsNumber,
                    ':recipient_number' => $recipients[0],
                    ':body' => $part['body'],
                    ':attachment_ids' => json_encode($partMediaId === null ? [] : [$partMediaId], JSON_THROW_ON_ERROR),
                    ':scheduled_at' => $scheduled['utc'],
                    ':timezone' => (string) $preferences['timezone'],
                    ':created_at' => $now,
                    ':updated_at' => $now,
                    ':message_type' => $messageType,
                    ':recipients_json' => $recipientsJson,
                    ':session_id' => $sessionId,
                    ':idempotency_key' => bin2hex(random_bytes(32)),
                    ':depends_on_id' => $dependsOnId,
                    ':initiator_id' => $initiatorUserId,
                    ':initiator_username' => $initiatorName,
                ]);
                $createdParts[] = [
                    'id' => (int) $this->pdo->lastInsertId(),
                    'scheduled_at' => $scheduled['utc'],
                    'local_time' => $scheduled['local'],
                    'timezone' => $scheduled['timezone'],
                    'message_type' => $messageType,
                    'recipient_count' => count($recipients),
                    'depends_on_id' => $dependsOnId,
                ];
            }
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        $summary = $createdParts[0];
        $summary['parts'] = $createdParts;
        return $summary;
    }

    /** @param list<string> $recipients */
    public function createCampaign(
        int $ownerId,
        string $name,
        string $smsNumber,
        array $recipients,
        string $body,
        ?int $mediaId,
        string $scheduledLocal,
        int $throttlePerMinute,
        bool $consentConfirmed,
        array $preferences
    ): array {
        $name = trim($name);
        if ($name === '' || strlen($name) > 100) {
            throw new HttpException(422, 'invalid_campaign_name', 'Campaign names must contain 1 to 100 characters.');
        }
        if (!$consentConfirmed) {
            throw new HttpException(422, 'campaign_consent_confirmation_required', 'Confirm you are authorized to send this campaign before creating it.');
        }
        if ($throttlePerMinute < 1 || $throttlePerMinute > 60) {
            throw new HttpException(422, 'invalid_campaign_throttle', 'Choose a per-minute throttle between 1 and 60 messages.');
        }
        $smsNumber = PhoneNumber::normalize($smsNumber);
        $this->assertSender($ownerId, $smsNumber);
        $recipients = $this->normalizeRecipients($recipients, 500);
        $body = $this->validateBody($body);
        $this->assertNotOptedOut($ownerId, $smsNumber, $recipients);
        $this->validateAttachment($ownerId, $mediaId);
        $scheduled = $this->resolveSchedule($scheduledLocal, $preferences);

        $now = self::utcNow();
        $attachmentsJson = json_encode($mediaId === null ? [] : [$mediaId], JSON_THROW_ON_ERROR);
        $this->pdo->beginTransaction();
        try {
            $this->assertSender($ownerId, $smsNumber);
            $insertCampaign = $this->pdo->prepare(
                'INSERT INTO campaigns (owner_user_id, name, sms_number, body, attachment_ids_json, status,
                    consent_confirmed_at, scheduled_at, timezone, throttle_per_minute, created_at, updated_at, next_send_at)
                 VALUES (:owner_id, :name, :sms_number, :body, :attachments, \'queued\', :consent_at, :scheduled_at,
                    :timezone, :throttle, :created_at, :updated_at, :next_send_at)'
            );
            $insertCampaign->execute([
                ':owner_id' => $ownerId,
                ':name' => $name,
                ':sms_number' => $smsNumber,
                ':body' => $body,
                ':attachments' => $attachmentsJson,
                ':consent_at' => $now,
                ':scheduled_at' => $scheduled['utc'],
                ':timezone' => $scheduled['timezone'],
                ':throttle' => $throttlePerMinute,
                ':created_at' => $now,
                ':updated_at' => $now,
                ':next_send_at' => $scheduled['utc'],
            ]);
            $campaignId = (int) $this->pdo->lastInsertId();
            $insertRecipient = $this->pdo->prepare(
                'INSERT INTO campaign_recipients (campaign_id, recipient_number, status, attempts, next_attempt_at,
                    created_at, updated_at, idempotency_key, max_attempts)
                 VALUES (:campaign_id, :recipient_number, \'queued\', 0, :next_attempt_at, :created_at, :updated_at, :idempotency_key, 5)'
            );
            foreach ($recipients as $recipient) {
                $insertRecipient->execute([
                    ':campaign_id' => $campaignId,
                    ':recipient_number' => $recipient,
                    ':next_attempt_at' => $scheduled['utc'],
                    ':created_at' => $now,
                    ':updated_at' => $now,
                    ':idempotency_key' => bin2hex(random_bytes(32)),
                ]);
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
        return [
            'id' => $campaignId,
            'scheduled_at' => $scheduled['utc'],
            'local_time' => $scheduled['local'],
            'timezone' => $scheduled['timezone'],
            'recipient_count' => count($recipients),
            'message_type' => $mediaId === null ? 'sms' : 'mms',
        ];
    }

    public function controlScheduledMessage(int $ownerId, int $messageId, string $action, bool $confirmNotDelivered = false): void
    {
        $now = self::utcNow();
        $this->pdo->beginTransaction();
        try {
            if ($action === 'cancel') {
                $update = $this->pdo->prepare(
                    'UPDATE scheduled_messages SET status = \'cancelled\', updated_at = :now
                     WHERE id = :id AND owner_user_id = :owner_id AND status = \'queued\''
                );
                $update->execute([':now' => $now, ':id' => $messageId, ':owner_id' => $ownerId]);
            } elseif ($action === 'retry_uncertain' && $confirmNotDelivered) {
                $update = $this->pdo->prepare(
                    'UPDATE scheduled_messages SET status = \'queued\', attempts = 0, scheduled_at = :now,
                        last_error_code = NULL, claimed_at = NULL, claim_token = NULL, updated_at = :now
                     WHERE id = :id AND owner_user_id = :owner_id AND status = \'failed\' AND last_error_code = \'delivery_uncertain\''
                );
                $update->execute([':now' => $now, ':id' => $messageId, ':owner_id' => $ownerId]);
            } else {
                throw new HttpException(422, 'invalid_schedule_action', 'Choose a valid scheduled-message action and confirm any uncertain retry.');
            }
            if ($update->rowCount() !== 1) {
                throw new HttpException(409, 'scheduled_message_not_actionable', 'That queued message could not be changed. Refresh the page and review its current status.');
            }
            if ($action === 'cancel') {
                $cancelDependent = $this->pdo->prepare(
                    'UPDATE scheduled_messages SET status = \'cancelled\', updated_at = :now
                     WHERE owner_user_id = :owner_id AND depends_on_id = :message_id AND status = \'queued\''
                );
                $cancelDependent->execute([':now' => $now, ':owner_id' => $ownerId, ':message_id' => $messageId]);
            }
            $eventStatus = $action === 'cancel' ? 'cancelled' : 'queued';
            $detail = $action === 'cancel' ? 'cancelled_by_owner' : null;
            $event = $this->pdo->prepare(
                'UPDATE auto_reply_events SET status = :status, detail_code = :detail, updated_at = :now
                 WHERE owner_user_id = :owner_id AND scheduled_message_id = :scheduled_id'
            );
            $event->execute([
                ':status' => $eventStatus,
                ':detail' => $detail,
                ':now' => $now,
                ':owner_id' => $ownerId,
                ':scheduled_id' => $messageId,
            ]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function controlCampaign(int $ownerId, int $campaignId, string $action, bool $confirmNotDelivered = false): void
    {
        $now = self::utcNow();
        $this->pdo->beginTransaction();
        try {
            $select = $this->pdo->prepare('SELECT id, status, scheduled_at, claim_token FROM campaigns WHERE id = :id AND owner_user_id = :owner_id LIMIT 1');
            $select->execute([':id' => $campaignId, ':owner_id' => $ownerId]);
            $campaign = $select->fetch();
            if (!is_array($campaign)) {
                throw new HttpException(404, 'campaign_not_found', 'That campaign could not be found.');
            }
            if ($action === 'pause') {
                $update = $this->pdo->prepare('UPDATE campaigns SET status = \'paused\', updated_at = :now WHERE id = :id AND status IN (\'queued\', \'running\')');
                $update->execute([':now' => $now, ':id' => $campaignId]);
            } elseif ($action === 'resume') {
                $inFlight = $this->pdo->prepare('SELECT 1 FROM campaign_recipients WHERE campaign_id = :id AND status = \'sending\' LIMIT 1');
                $inFlight->execute([':id' => $campaignId]);
                if (($campaign['claim_token'] ?? null) !== null || $inFlight->fetchColumn() !== false) {
                    throw new HttpException(409, 'campaign_send_in_flight', 'A campaign message is still in progress. Wait for the worker to finish or for its stale claim to be marked uncertain before resuming.');
                }
                $next = is_string($campaign['scheduled_at']) && $campaign['scheduled_at'] > $now ? $campaign['scheduled_at'] : $now;
                $update = $this->pdo->prepare('UPDATE campaigns SET status = \'queued\', next_send_at = :next, claim_token = NULL, updated_at = :now WHERE id = :id AND status = \'paused\'');
                $update->execute([':next' => $next, ':now' => $now, ':id' => $campaignId]);
            } elseif ($action === 'cancel') {
                $update = $this->pdo->prepare('UPDATE campaigns SET status = \'cancelled\', claim_token = NULL, updated_at = :now WHERE id = :id AND status IN (\'draft\', \'queued\', \'running\', \'paused\')');
                $update->execute([':now' => $now, ':id' => $campaignId]);
                $cancelRecipients = $this->pdo->prepare('UPDATE campaign_recipients SET status = \'cancelled\', updated_at = :now WHERE campaign_id = :id AND status = \'queued\'');
                $cancelRecipients->execute([':now' => $now, ':id' => $campaignId]);
            } elseif ($action === 'retry_uncertain' && $confirmNotDelivered) {
                if (!in_array((string) $campaign['status'], ['paused', 'failed', 'queued'], true)) {
                    throw new HttpException(409, 'campaign_not_actionable', 'Pause the campaign and wait for any in-flight send to finish before retrying an uncertain recipient.');
                }
                $inFlight = $this->pdo->prepare('SELECT 1 FROM campaign_recipients WHERE campaign_id = :id AND status = \'sending\' LIMIT 1');
                $inFlight->execute([':id' => $campaignId]);
                if (($campaign['claim_token'] ?? null) !== null || $inFlight->fetchColumn() !== false) {
                    throw new HttpException(409, 'campaign_send_in_flight', 'A campaign message is still in progress. Wait for the worker to finish or for its stale claim to be marked uncertain before retrying.');
                }
                $retry = $this->pdo->prepare(
                    'UPDATE campaign_recipients SET status = \'queued\', attempts = 0, next_attempt_at = :now,
                        last_error_code = NULL, claimed_at = NULL, claim_token = NULL, updated_at = :now
                     WHERE campaign_id = :campaign_id AND status = \'failed\' AND last_error_code = \'delivery_uncertain\''
                );
                $retry->execute([':now' => $now, ':campaign_id' => $campaignId]);
                if ($retry->rowCount() === 0) {
                    throw new HttpException(409, 'campaign_no_uncertain_recipients', 'This campaign has no uncertain recipients to retry.');
                }
                $update = $this->pdo->prepare('UPDATE campaigns SET status = \'queued\', next_send_at = :now, claim_token = NULL, updated_at = :now WHERE id = :id AND status IN (\'paused\', \'failed\', \'queued\')');
                $update->execute([':now' => $now, ':id' => $campaignId]);
            } else {
                throw new HttpException(422, 'invalid_campaign_action', 'Choose a valid campaign action and confirm any uncertain retry.');
            }
            if ($update->rowCount() !== 1) {
                throw new HttpException(409, 'campaign_not_actionable', 'That campaign could not be changed. Refresh the page and review its current status.');
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @return list<array<string, mixed>> */
    public function scheduledMessages(int $ownerId, int $limit = 50): array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, sms_number, recipient_number, recipients_json, body, message_type, scheduled_at,
                    timezone, status, attempts, last_error_code, sent_at
             FROM scheduled_messages WHERE owner_user_id = :owner_id
             ORDER BY scheduled_at DESC, id DESC LIMIT :limit'
        );
        $statement->bindValue(':owner_id', $ownerId, PDO::PARAM_INT);
        $statement->bindValue(':limit', max(1, min(100, $limit)), PDO::PARAM_INT);
        $statement->execute();
        return $statement->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    public function campaigns(int $ownerId, int $limit = 50): array
    {
        $statement = $this->pdo->prepare(
            'SELECT c.id, c.name, c.sms_number, c.status, c.scheduled_at, c.timezone, c.throttle_per_minute,
                    c.consent_confirmed_at,
                    SUM(CASE WHEN r.status IN (\'queued\', \'sending\') THEN 1 ELSE 0 END) AS pending_count,
                    SUM(CASE WHEN r.status IN (\'sent\', \'delivered\') THEN 1 ELSE 0 END) AS sent_count,
                    SUM(CASE WHEN r.status IN (\'failed\', \'invalid\', \'opted_out\') THEN 1 ELSE 0 END) AS blocked_count,
                    SUM(CASE WHEN r.status = \'failed\' AND r.last_error_code = \'delivery_uncertain\' THEN 1 ELSE 0 END) AS uncertain_count
             FROM campaigns c LEFT JOIN campaign_recipients r ON r.campaign_id = c.id
             WHERE c.owner_user_id = :owner_id
             GROUP BY c.id ORDER BY c.created_at DESC, c.id DESC LIMIT :limit'
        );
        $statement->bindValue(':owner_id', $ownerId, PDO::PARAM_INT);
        $statement->bindValue(':limit', max(1, min(100, $limit)), PDO::PARAM_INT);
        $statement->execute();
        return $statement->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    public function recentConsents(int $ownerId, int $limit = 50): array
    {
        $statement = $this->pdo->prepare(
            'SELECT sms_number, remote_number, consent_status, source, occurred_at
             FROM consent_log WHERE owner_user_id = :owner_id ORDER BY id DESC LIMIT :limit'
        );
        $statement->bindValue(':owner_id', $ownerId, PDO::PARAM_INT);
        $statement->bindValue(':limit', max(1, min(100, $limit)), PDO::PARAM_INT);
        $statement->execute();
        return $statement->fetchAll();
    }

    /** @return array{session_id: string, recipients: list<string>}|null */
    public function composeFromSession(int $ownerId, string $sessionId): ?array
    {
        if ($sessionId === '' || strlen($sessionId) > 255) {
            return null;
        }
        $statement = $this->pdo->prepare(
            'SELECT s.session_id, s.remote, s.participants, s.smsani, s.remote_deleted_at, s.local_deleted_at,
                    f.folder_key, l.ns_domain
             FROM sessions_cache s
             JOIN user_ns_links l ON l.user_id = s.owner_user_id
             LEFT JOIN session_folder sf ON sf.owner_user_id = s.owner_user_id AND sf.session_id = s.session_id
             LEFT JOIN folders f ON f.id = sf.folder_id AND f.owner_user_id = sf.owner_user_id
             WHERE s.owner_user_id = :owner_id AND s.session_id = :session_id AND s.ns_domain = l.ns_domain LIMIT 1'
        );
        $statement->execute([':owner_id' => $ownerId, ':session_id' => $sessionId]);
        $session = $statement->fetch();
        if (!is_array($session) || $session['remote_deleted_at'] !== null || $session['local_deleted_at'] !== null
            || in_array((string) ($session['folder_key'] ?? ''), ['spam', 'deleted'], true)) {
            return null;
        }
        $recipients = $this->sessionRecipients((string) $session['remote'], (string) $session['participants']);
        if ($recipients === []) {
            return null;
        }
        return ['session_id' => (string) $session['session_id'], 'recipients' => $recipients,
            'cached_sms_number' => (string) $session['smsani']];
    }

    /** @return array{opted_in: bool, opted_out: bool, status: string} */
    public function consentState(int $ownerId, string $smsNumber, string $remoteNumber): array
    {
        $statement = $this->pdo->prepare(
            'SELECT consent_status FROM consent_log WHERE owner_user_id = :owner_id AND sms_number = :sms_number
                AND remote_number = :remote_number ORDER BY occurred_at DESC, id DESC LIMIT 1'
        );
        $statement->execute([':owner_id' => $ownerId, ':sms_number' => $smsNumber, ':remote_number' => $remoteNumber]);
        $status = $statement->fetchColumn();
        $optOut = $this->pdo->prepare(
            'SELECT 1 FROM opt_outs WHERE owner_user_id = :owner_id AND sms_number = :sms_number
                AND remote_number = :remote_number AND (opted_in_at IS NULL OR opted_out_at > opted_in_at) LIMIT 1'
        );
        $optOut->execute([':owner_id' => $ownerId, ':sms_number' => $smsNumber, ':remote_number' => $remoteNumber]);
        $optedOut = $optOut->fetchColumn() !== false
            || in_array($status, ['opted_out', 'revoked'], true);
        if ($optedOut || $status !== 'opted_in') {
            return [
                'opted_in' => false,
                'opted_out' => $optedOut,
                'status' => is_string($status) ? $status : 'unknown',
            ];
        }
        return ['opted_in' => true, 'opted_out' => false, 'status' => 'opted_in'];
    }

    /** @param list<string> $recipients */
    private function assertNotOptedOut(int $ownerId, string $smsNumber, array $recipients): void
    {
        foreach ($recipients as $recipient) {
            if ($this->consentState($ownerId, $smsNumber, $recipient)['opted_out']) {
                throw new HttpException(422, 'recipient_opted_out', 'A recipient who has opted out cannot be messaged unless a later valid opt-in clears the block.');
            }
        }
    }

    private function assertSender(int $ownerId, string $smsNumber): array
    {
        $sender = (new SenderAccess($this->pdo))->senderForSending($ownerId, $smsNumber);
        if (!is_array($sender)) {
            throw new HttpException(403, 'sender_number_not_assigned', 'Choose an active sender number assigned to your linked NetSapiens identity.');
        }
        return $sender;
    }

    private function normalizeRecipients(array $recipients, int $maximum): array
    {
        $normalized = [];
        foreach ($recipients as $recipient) {
            if (!is_string($recipient)) {
                throw new HttpException(422, 'invalid_phone_number', 'Enter valid recipient phone numbers.');
            }
            $number = PhoneNumber::normalize($recipient);
            if (!in_array($number, $normalized, true)) {
                $normalized[] = $number;
            }
            if (count($normalized) > $maximum) {
                throw new HttpException(422, 'too_many_recipients', 'The recipient limit was exceeded.');
            }
        }
        if ($normalized === []) {
            throw new HttpException(422, 'recipient_required', 'Enter at least one recipient phone number.');
        }
        return $normalized;
    }

    private function validateBody(string $body): string
    {
        $body = trim($body);
        $characters = preg_match_all('/./us', $body);
        if ($body === '' || $characters === false || $characters > 5000) {
            throw new HttpException(422, 'invalid_message_body', 'Messages must contain 1 to 5,000 valid UTF-8 characters.');
        }
        return $body;
    }

    private function validateAttachment(int $ownerId, ?int $mediaId): void
    {
        if ($mediaId === null) {
            return;
        }
        if ($mediaId < 1 || $this->media->attachmentForSend($ownerId, $mediaId) === null) {
            throw new HttpException(422, 'invalid_attachment', 'The image attachment is unavailable. Upload the image again.');
        }
    }

    private function validateSession(int $ownerId, array $sender, array $recipients, ?string $sessionId): ?string
    {
        if ($sessionId === null || trim($sessionId) === '') {
            return null;
        }
        if ($sessionId === '' || strlen($sessionId) > 255 || preg_match('/^[A-Za-z0-9._@+-]+$/D', $sessionId) !== 1) {
            throw new HttpException(422, 'invalid_messagesession_identifier', 'The selected conversation cannot be used for sending.');
        }
        $query = $this->pdo->prepare(
            'SELECT s.remote, s.participants, s.ns_domain, s.remote_deleted_at, s.local_deleted_at,
                    f.folder_key
             FROM sessions_cache s
             LEFT JOIN session_folder sf ON sf.owner_user_id = s.owner_user_id AND sf.session_id = s.session_id
             LEFT JOIN folders f ON f.id = sf.folder_id AND f.owner_user_id = sf.owner_user_id
             WHERE s.owner_user_id = :owner_id AND s.session_id = :session_id LIMIT 1'
        );
        $query->execute([':owner_id' => $ownerId, ':session_id' => $sessionId]);
        $session = $query->fetch();
        if (!is_array($session) || $session['remote_deleted_at'] !== null || $session['local_deleted_at'] !== null
            || in_array((string) ($session['folder_key'] ?? ''), ['spam', 'deleted'], true)
            || $session['ns_domain'] !== $sender['ns_domain']) {
            throw new HttpException(422, 'invalid_messagesession', 'The selected conversation is unavailable for sending.');
        }
        $knownRecipients = $this->sessionRecipients((string) $session['remote'], (string) $session['participants']);
        $providedRecipients = $recipients;
        sort($knownRecipients, SORT_STRING);
        sort($providedRecipients, SORT_STRING);
        if ($knownRecipients === [] || $providedRecipients !== $knownRecipients) {
            throw new HttpException(422, 'session_recipient_mismatch', 'The recipient list must match the selected conversation participants.');
        }
        return $sessionId;
    }

    /** @return list<string> */
    private function sessionRecipients(string $remote, string $participants): array
    {
        foreach ([$remote, $participants] as $source) {
            $recipients = [];
            foreach (preg_split('/[,;]+/', $source) ?: [] as $candidate) {
                $candidate = trim($candidate);
                if ($candidate === '') {
                    continue;
                }
                try {
                    $number = PhoneNumber::normalize($candidate);
                    if (!in_array($number, $recipients, true)) {
                        $recipients[] = $number;
                    }
                } catch (HttpException) {
                    continue;
                }
            }
            if ($recipients !== []) {
                return $recipients;
            }
        }
        return [];
    }

    /** @return array{utc: string, local: string, timezone: string} */
    private function resolveSchedule(string $scheduledLocal, array $preferences): array
    {
        $timezoneName = (string) ($preferences['timezone'] ?? 'UTC');
        $timezone = $this->assertTimezone($timezoneName);
        if (trim($scheduledLocal) === '') {
            $instant = new DateTimeImmutable('now', $timezone);
        } else {
            if (strlen($scheduledLocal) !== 16 || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $scheduledLocal) !== 1) {
                throw new HttpException(422, 'invalid_schedule_time', 'Choose a valid local date and time.');
            }
            $instant = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $scheduledLocal, $timezone);
            $errors = DateTimeImmutable::getLastErrors();
            if (!$instant instanceof DateTimeImmutable
                || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
                || $instant->format('Y-m-d\TH:i') !== $scheduledLocal) {
                throw new HttpException(422, 'invalid_schedule_time', 'Choose a valid local date and time.');
            }
        }
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if ($instant < $now->modify('-60 seconds') || $instant > $now->modify('+90 days')) {
            throw new HttpException(422, 'schedule_out_of_range', 'Schedule messages from the present through the next 90 days.');
        }
        $allowed = $this->quietHours->nextAllowedAt($instant, $preferences);
        if ($allowed > $now->modify('+90 days')) {
            throw new HttpException(422, 'schedule_out_of_range', 'The quiet-hours deferral falls outside the 90-day scheduling window.');
        }
        return [
            'utc' => $allowed->format('Y-m-d\TH:i:s\Z'),
            'local' => $allowed->setTimezone($timezone)->format('Y-m-d H:i'),
            'timezone' => $timezoneName,
        ];
    }

    private function assertTimezone(string $timezone): DateTimeZone
    {
        if (!in_array($timezone, DateTimeZone::listIdentifiers(), true) && $timezone !== 'UTC') {
            throw new HttpException(422, 'invalid_timezone', 'Choose a valid IANA timezone.');
        }
        try {
            return new DateTimeZone($timezone);
        } catch (\Throwable) {
            throw new HttpException(422, 'invalid_timezone', 'Choose a valid IANA timezone.');
        }
    }

    private static function utcNow(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }
}
