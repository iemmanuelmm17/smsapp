<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use SmsApp\NetSapiens\MessagingProviderInterface;
use SmsApp\NetSapiens\NetSapiensException;
use Throwable;

final class OutboundWorker
{
    private readonly OutboundService $outbound;
    private readonly QuietHours $quietHours;

    public function __construct(
        private readonly PDO $pdo,
        private readonly MessagingProviderInterface $provider,
        private readonly MediaStorage $media,
        ?QuietHours $quietHours = null
    ) {
        $this->quietHours = $quietHours ?? new QuietHours();
        $this->outbound = new OutboundService($pdo, $media, $this->quietHours);
    }

    /** @return array{scheduled: int, campaign_recipients: int, sent: int, retried: int, deferred: int, failed: int, uncertain: int} */
    public function run(int $maximum = 50, ?DateTimeImmutable $now = null): array
    {
        $maximum = max(1, min(250, $maximum));
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $nowSql = $now->format('Y-m-d\TH:i:s\Z');
        $this->expireStaleClaims($now);
        $result = [
            'scheduled' => 0,
            'campaign_recipients' => 0,
            'sent' => 0,
            'retried' => 0,
            'deferred' => 0,
            'failed' => 0,
            'uncertain' => 0,
        ];

        for ($processed = 0; $processed < $maximum; $processed++) {
            $job = $this->claimScheduled($nowSql);
            if ($job !== null) {
                $outcome = $this->sendScheduled($job, $now);
                $result['scheduled']++;
                $this->countOutcome($result, $outcome);
                continue;
            }
            $campaign = $this->claimCampaignRecipient($nowSql);
            if ($campaign !== null) {
                $outcome = $this->sendCampaignRecipient($campaign, $now);
                $result['campaign_recipients']++;
                $this->countOutcome($result, $outcome);
                continue;
            }
            break;
        }
        return $result;
    }

    /**
     * Process one due row synchronously from a browser request without draining the
     * background queue. The same claim token and preflight checks still guard the send.
     * @return array{status:string, error_code:?string, scheduled_at:string}
     */
    public function sendScheduledMessageImmediately(
        int $ownerId,
        int $scheduledMessageId,
        ?DateTimeImmutable $now = null
    ): array {
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $job = $this->claimScheduledById(
            $ownerId,
            $scheduledMessageId,
            $now->format('Y-m-d\TH:i:s\Z')
        );
        if ($job !== null) {
            $this->sendScheduled($job, $now);
        }

        $state = $this->pdo->prepare(
            'SELECT status, last_error_code, scheduled_at FROM scheduled_messages
             WHERE id = :id AND owner_user_id = :owner_id LIMIT 1'
        );
        $state->execute([':id' => $scheduledMessageId, ':owner_id' => $ownerId]);
        $row = $state->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return ['status' => 'not_found', 'error_code' => null, 'scheduled_at' => ''];
        }
        return [
            'status' => (string) $row['status'],
            'error_code' => is_string($row['last_error_code'] ?? null) ? (string) $row['last_error_code'] : null,
            'scheduled_at' => (string) $row['scheduled_at'],
        ];
    }

    private function claimScheduledById(int $ownerId, int $scheduledMessageId, string $now): ?array
    {
        if ($ownerId < 1 || $scheduledMessageId < 1) {
            return null;
        }
        $this->pdo->beginTransaction();
        try {
            $select = $this->pdo->prepare(
                'SELECT * FROM scheduled_messages
                 WHERE id = :id AND owner_user_id = :owner_id AND status = \'queued\' AND scheduled_at <= :now
                    AND (depends_on_id IS NULL OR EXISTS (
                        SELECT 1 FROM scheduled_messages dependency
                        WHERE dependency.id = scheduled_messages.depends_on_id
                            AND dependency.owner_user_id = scheduled_messages.owner_user_id
                            AND (dependency.status = \'sent\' OR (dependency.status = \'failed\'
                                AND COALESCE(dependency.last_error_code, \'\') <> \'delivery_uncertain\'))
                    ))
                 LIMIT 1'
            );
            $select->execute([':id' => $scheduledMessageId, ':owner_id' => $ownerId, ':now' => $now]);
            $row = $select->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                $this->pdo->commit();
                return null;
            }
            $token = bin2hex(random_bytes(24));
            $update = $this->pdo->prepare(
                'UPDATE scheduled_messages SET status = \'claimed\', attempts = attempts + 1,
                    claimed_at = :claimed_at, claim_token = :claim_token, updated_at = :updated_at
                 WHERE id = :id AND owner_user_id = :owner_id AND status = \'queued\' AND scheduled_at <= :now
                    AND (depends_on_id IS NULL OR EXISTS (
                        SELECT 1 FROM scheduled_messages dependency
                        WHERE dependency.id = scheduled_messages.depends_on_id
                            AND dependency.owner_user_id = scheduled_messages.owner_user_id
                            AND (dependency.status = \'sent\' OR (dependency.status = \'failed\'
                                AND COALESCE(dependency.last_error_code, \'\') <> \'delivery_uncertain\'))
                    ))'
            );
            $update->execute([
                ':claimed_at' => $now,
                ':claim_token' => $token,
                ':updated_at' => $now,
                ':id' => $scheduledMessageId,
                ':owner_id' => $ownerId,
                ':now' => $now,
            ]);
            if ($update->rowCount() !== 1) {
                $this->pdo->rollBack();
                return null;
            }
            $this->pdo->commit();
            $row['status'] = 'claimed';
            $row['attempts'] = (int) $row['attempts'] + 1;
            $row['claimed_at'] = $now;
            $row['claim_token'] = $token;
            return $row;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function claimScheduled(string $now): ?array
    {
        $this->pdo->beginTransaction();
        try {
            $select = $this->pdo->prepare(
                'SELECT * FROM scheduled_messages WHERE status = \'queued\' AND scheduled_at <= :now
                    AND (depends_on_id IS NULL OR EXISTS (
                        SELECT 1 FROM scheduled_messages dependency
                        WHERE dependency.id = scheduled_messages.depends_on_id
                            AND dependency.owner_user_id = scheduled_messages.owner_user_id
                            AND (dependency.status = \'sent\' OR (dependency.status = \'failed\'
                                AND COALESCE(dependency.last_error_code, \'\') <> \'delivery_uncertain\'))
                    ))
                 ORDER BY scheduled_at, id LIMIT 1'
            );
            $select->execute([':now' => $now]);
            $row = $select->fetch();
            if (!is_array($row)) {
                $this->pdo->commit();
                return null;
            }
            $token = bin2hex(random_bytes(24));
            $update = $this->pdo->prepare(
                'UPDATE scheduled_messages SET status = \'claimed\', attempts = attempts + 1,
                    claimed_at = :claimed_at, claim_token = :claim_token, updated_at = :updated_at
                 WHERE id = :id AND status = \'queued\'
                    AND (depends_on_id IS NULL OR EXISTS (
                        SELECT 1 FROM scheduled_messages dependency
                        WHERE dependency.id = scheduled_messages.depends_on_id
                            AND dependency.owner_user_id = scheduled_messages.owner_user_id
                            AND (dependency.status = \'sent\' OR (dependency.status = \'failed\'
                                AND COALESCE(dependency.last_error_code, \'\') <> \'delivery_uncertain\'))
                    ))'
            );
            $update->execute([
                ':claimed_at' => $now,
                ':claim_token' => $token,
                ':updated_at' => $now,
                ':id' => (int) $row['id'],
            ]);
            if ($update->rowCount() !== 1) {
                $this->pdo->rollBack();
                return null;
            }
            $this->pdo->commit();
            $row['attempts'] = (int) $row['attempts'] + 1;
            $row['claim_token'] = $token;
            return $row;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function claimCampaignRecipient(string $now): ?array
    {
        $this->pdo->beginTransaction();
        try {
            $select = $this->pdo->prepare(
                'SELECT c.id AS campaign_id, c.owner_user_id, c.name AS campaign_name, c.sms_number, c.body,
                        c.attachment_ids_json, c.status AS campaign_status, c.consent_confirmed_at,
                        c.scheduled_at AS campaign_scheduled_at, c.timezone, c.throttle_per_minute,
                        r.id AS recipient_id, r.message_id, r.recipient_number, r.attempts AS recipient_attempts,
                        r.max_attempts, r.idempotency_key
                 FROM campaigns c
                 JOIN campaign_recipients r ON r.campaign_id = c.id
                 WHERE c.status IN (\'queued\', \'running\') AND c.claim_token IS NULL
                    AND c.consent_confirmed_at IS NOT NULL
                    AND c.scheduled_at <= :now AND COALESCE(c.next_send_at, c.scheduled_at) <= :now
                    AND r.status = \'queued\' AND COALESCE(r.next_attempt_at, c.scheduled_at) <= :now
                 ORDER BY COALESCE(c.next_send_at, c.scheduled_at), c.id, r.id LIMIT 1'
            );
            $select->execute([':now' => $now]);
            $row = $select->fetch();
            if (!is_array($row)) {
                $this->pdo->commit();
                return null;
            }
            $token = bin2hex(random_bytes(24));
            $claimCampaign = $this->pdo->prepare(
                'UPDATE campaigns SET status = CASE WHEN status = \'queued\' THEN \'running\' ELSE status END,
                    claim_token = :token, updated_at = :now
                 WHERE id = :id AND status IN (\'queued\', \'running\') AND claim_token IS NULL'
            );
            $claimCampaign->execute([':token' => $token, ':now' => $now, ':id' => (int) $row['campaign_id']]);
            if ($claimCampaign->rowCount() !== 1) {
                $this->pdo->rollBack();
                return null;
            }
            $claimRecipient = $this->pdo->prepare(
                'UPDATE campaign_recipients SET status = \'sending\', attempts = attempts + 1,
                    claimed_at = :now, claim_token = :token, updated_at = :now
                 WHERE id = :id AND status = \'queued\''
            );
            $claimRecipient->execute([':now' => $now, ':token' => $token, ':id' => (int) $row['recipient_id']]);
            if ($claimRecipient->rowCount() !== 1) {
                $this->pdo->rollBack();
                return null;
            }
            $this->pdo->commit();
            $row['claim_token'] = $token;
            $row['recipient_attempts'] = (int) $row['recipient_attempts'] + 1;
            return $row;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function sendScheduled(array $job, DateTimeImmutable $now, bool $allowRateLimitRetry = true): string
    {
        $ownerId = (int) $job['owner_user_id'];
        $recipients = $this->decodeRecipients((string) $job['recipients_json']);
        if ($recipients === []) {
            $this->finishScheduled($job, 'failed', 'invalid_recipients', null, $now);
            return 'failed';
        }
        $lateSeconds = max(0, (int) $job['max_lateness_seconds']);
        try {
            $scheduledAt = new DateTimeImmutable((string) $job['scheduled_at'], new DateTimeZone('UTC'));
        } catch (Throwable) {
            $this->finishScheduled($job, 'failed', 'invalid_schedule_time', null, $now);
            return 'failed';
        }
        if ($scheduledAt < $now->modify('-' . $lateSeconds . ' seconds')) {
            $this->finishScheduled($job, 'failed', 'message_too_late', null, $now);
            return 'failed';
        }

        $complianceKind = (string) ($job['compliance_kind'] ?? '');
        $isComplianceReply = in_array($complianceKind, ['stop', 'start', 'help'], true);
        try {
            $sender = $this->senderForOwner($ownerId, (string) $job['sms_number']);
            $eligibility = $this->scheduledEligibility($ownerId, $job, $recipients, $complianceKind);
            if ($eligibility !== 'eligible') {
                $this->finishScheduled($job, 'failed', $eligibility, null, $now);
                return 'failed';
            }
            if (!$isComplianceReply) {
                $preferences = $this->outbound->preferences($ownerId);
                $allowed = $this->quietHours->nextAllowedAt($now, $preferences);
                if ($allowed > $now) {
                    $this->deferScheduled($job, $allowed, $now);
                    return 'deferred';
                }
            }
            // Split a legacy text-plus-image row before media preflight so that a
            // missing/corrupt image cannot discard its separately deliverable text.
            $job = $this->separateLegacyScheduledMmsText($job, $now);
            $payload = $this->messagePayload($ownerId, $job, $recipients);

            // Active opt-out and sender assignment are checked again immediately before the
            // provider write, after message/media preflight has completed.
            $sender = $this->senderForOwner($ownerId, (string) $job['sms_number']);
            $eligibility = $this->scheduledEligibility($ownerId, $job, $recipients, $complianceKind);
            if ($eligibility !== 'eligible') {
                $this->finishScheduled($job, 'failed', $eligibility, null, $now);
                return 'failed';
            }
        } catch (Throwable) {
            $this->finishScheduled($job, 'failed', 'message_preflight_failed', null, $now);
            return 'failed';
        }

        try {
            $response = $this->provider->sendMessage(
                (string) $sender['ns_domain'],
                (string) $sender['owner_ns_user'],
                is_string($job['session_id'] ?? null) && $job['session_id'] !== '' ? (string) $job['session_id'] : null,
                $payload
            );
            $providerMessageId = $this->responseMessageId($response);
            $this->finishScheduled($job, 'sent', null, $now->format('Y-m-d\TH:i:s\Z'), $now, null, $providerMessageId);
            return 'sent';
        } catch (NetSapiensException $exception) {
            return $this->handleScheduledProviderFailure($job, $exception, $now, $allowRateLimitRetry);
        } catch (Throwable) {
            $this->finishScheduled($job, 'failed', 'delivery_uncertain', null, $now);
            return 'uncertain';
        }
    }

    /** @param list<string> $recipients */
    private function scheduledEligibility(int $ownerId, array $job, array $recipients, string $complianceKind): string
    {
        if (in_array($complianceKind, ['stop', 'start', 'help'], true)) {
            return $this->complianceReplyEligibility($ownerId, $job, $recipients);
        }
        if (($job['source_message_id'] ?? null) !== null || ($job['auto_reply_rule_id'] ?? null) !== null) {
            return $this->automaticReplyEligibility($ownerId, $job, $recipients);
        }
        return $this->eligibility($ownerId, (string) $job['sms_number'], $recipients);
    }

    /** @param list<string> $recipients */
    private function automaticReplyEligibility(int $ownerId, array $job, array $recipients): string
    {
        $sourceId = (int) ($job['source_message_id'] ?? 0);
        $ruleId = (int) ($job['auto_reply_rule_id'] ?? 0);
        if (($job['compliance_kind'] ?? null) !== null || $sourceId < 1 || $ruleId < 1
            || count($recipients) !== 1 || $recipients[0] !== (string) ($job['recipient_number'] ?? '')) {
            return 'invalid_auto_reply';
        }

        $event = $this->pdo->prepare(
            "SELECT 1 FROM auto_reply_events e
             JOIN messages m ON m.id = e.message_id AND m.owner_user_id = e.owner_user_id
             JOIN auto_replies r ON r.id = e.auto_reply_id AND r.owner_user_id = e.owner_user_id
             WHERE e.owner_user_id = :owner AND e.message_id = :source
               AND e.scheduled_message_id = :scheduled AND e.event_kind = 'auto_reply' AND e.status = 'queued'
               AND e.auto_reply_id = :rule AND e.sms_number = :event_sms AND e.remote_number = :remote
               AND m.direction = 'inbound' AND r.sms_number = :rule_sms AND r.enabled = 1
             LIMIT 1"
        );
        $event->execute([
            ':owner' => $ownerId,
            ':source' => $sourceId,
            ':scheduled' => (int) $job['id'],
            ':rule' => $ruleId,
            ':event_sms' => (string) $job['sms_number'],
            ':rule_sms' => (string) $job['sms_number'],
            ':remote' => $recipients[0],
        ]);
        if ($event->fetchColumn() === false) {
            return 'auto_reply_not_active';
        }
        return $this->eligibility($ownerId, (string) $job['sms_number'], $recipients);
    }

    /** @param list<string> $recipients */
    private function complianceReplyEligibility(int $ownerId, array $job, array $recipients): string
    {
        $kind = (string) ($job['compliance_kind'] ?? '');
        if (!in_array($kind, ['stop', 'start', 'help'], true)
            || count($recipients) !== 1
            || $recipients[0] !== (string) ($job['recipient_number'] ?? '')
            || (int) ($job['source_message_id'] ?? 0) < 1) {
            return 'invalid_compliance_reply';
        }

        $ruleId = ($job['auto_reply_rule_id'] ?? null) === null ? null : (int) $job['auto_reply_rule_id'];
        $event = $this->pdo->prepare(
            "SELECT 1 FROM auto_reply_events e
             JOIN messages m ON m.id = e.message_id AND m.owner_user_id = e.owner_user_id
             WHERE e.owner_user_id = :owner AND e.message_id = :source
               AND e.scheduled_message_id = :scheduled AND e.event_kind = :kind AND e.status = 'queued'
               AND e.auto_reply_id IS :rule AND e.sms_number = :sms AND e.remote_number = :remote
               AND m.direction = 'inbound'
             LIMIT 1"
        );
        $event->execute([
            ':owner' => $ownerId,
            ':source' => (int) $job['source_message_id'],
            ':scheduled' => (int) $job['id'],
            ':kind' => $kind,
            ':rule' => $ruleId,
            ':sms' => (string) $job['sms_number'],
            ':remote' => $recipients[0],
        ]);
        if ($event->fetchColumn() === false) {
            return 'invalid_compliance_reply';
        }

        if ($kind === 'stop') {
            $state = $this->outbound->consentState($ownerId, (string) $job['sms_number'], $recipients[0]);
            return $state['status'] === 'opted_out' ? 'eligible' : 'compliance_state_changed';
        }
        if ($kind === 'start') {
            return $this->outbound->consentState($ownerId, (string) $job['sms_number'], $recipients[0])['opted_in']
                ? 'eligible'
                : 'compliance_state_changed';
        }
        if ($ruleId !== null) {
            $activeRule = $this->pdo->prepare(
                'SELECT 1 FROM auto_replies WHERE id = :rule AND owner_user_id = :owner
                   AND sms_number = :sms AND enabled = 1 LIMIT 1'
            );
            $activeRule->execute([':rule' => $ruleId, ':owner' => $ownerId, ':sms' => (string) $job['sms_number']]);
            if ($activeRule->fetchColumn() === false) {
                return 'auto_reply_not_active';
            }
        }
        // HELP is a direct, user-initiated support response, including when the sender is opted out.
        return 'eligible';
    }

    private function sendCampaignRecipient(array $job, DateTimeImmutable $now): string
    {
        $ownerId = (int) $job['owner_user_id'];
        $recipient = (string) $job['recipient_number'];
        $smsNumber = (string) $job['sms_number'];

        try {
            $sender = $this->senderForOwner($ownerId, $smsNumber);
            $eligibility = $this->eligibility($ownerId, $smsNumber, [$recipient]);
            if ($eligibility !== 'eligible') {
                $status = $eligibility === 'recipient_opted_out' ? 'opted_out' : 'invalid';
                $this->finishCampaignRecipient($job, $status, $eligibility, null, $now, false);
                return 'failed';
            }
            $preferences = $this->outbound->preferences($ownerId);
            $allowed = $this->quietHours->nextAllowedAt($now, $preferences);
            if ($allowed > $now) {
                $this->deferCampaignRecipient($job, $allowed, $now);
                return 'deferred';
            }
            $attachments = $this->decodeAttachments((string) $job['attachment_ids_json']);
            if (count($attachments) > 1) {
                $this->finishCampaignRecipient($job, 'failed', 'invalid_attachment', null, $now, false);
                return 'failed';
            }

            $payloads = [];
            if ($attachments !== []) {
                $mmsJob = $job;
                $mmsJob['message_type'] = 'mms';
                $payloads[] = ['type' => 'mms', 'payload' => $this->messagePayload($ownerId, $mmsJob, [$recipient])];
            }
            if (trim((string) $job['body']) !== '') {
                $smsJob = $job;
                $smsJob['message_type'] = 'sms';
                $smsJob['attachment_ids_json'] = '[]';
                $payloads[] = ['type' => 'sms', 'payload' => $this->messagePayload($ownerId, $smsJob, [$recipient])];
            }
            if ($payloads === []) {
                $this->finishCampaignRecipient($job, 'failed', 'invalid_message', null, $now, false);
                return 'failed';
            }

            // Recheck sender ownership and active opt-out after media preflight, before any POST.
            $sender = $this->senderForOwner($ownerId, $smsNumber);
            $finalEligibility = $this->eligibility($ownerId, $smsNumber, [$recipient]);
            if ($finalEligibility !== 'eligible') {
                $status = $finalEligibility === 'recipient_opted_out' ? 'opted_out' : 'invalid';
                $this->finishCampaignRecipient($job, $status, $finalEligibility, null, $now, false);
                return 'failed';
            }
        } catch (Throwable) {
            $this->finishCampaignRecipient($job, 'failed', 'message_preflight_failed', null, $now, false);
            return 'failed';
        }

        if (count($payloads) > 1) {
            return $this->sendSplitCampaignRecipient($job, $payloads, $sender, $now);
        }

        try {
            $response = $this->provider->sendMessage(
                (string) $sender['ns_domain'],
                (string) $sender['owner_ns_user'],
                null,
                $payloads[0]['payload']
            );
            $providerMessageId = $this->responseMessageId($response);
            $this->finishCampaignRecipient($job, 'sent', null, $now->format('Y-m-d\TH:i:s\Z'), $now, false, null, $providerMessageId);
            return 'sent';
        } catch (NetSapiensException $exception) {
            return $this->handleCampaignProviderFailure($job, $exception, $now);
        } catch (Throwable) {
            $this->finishCampaignRecipient($job, 'failed', 'delivery_uncertain', null, $now, true);
            return 'uncertain';
        }
    }

    /** @param list<array{type:string,payload:array<string,mixed>}> $payloads
     *  @param array<string,mixed> $sender
     */
    private function sendSplitCampaignRecipient(array $job, array $payloads, array $sender, DateTimeImmutable $now): string
    {
        $ownerId = (int) $job['owner_user_id'];
        $smsNumber = (string) $job['sms_number'];
        $recipient = (string) $job['recipient_number'];
        $providerMessageId = null;
        $failureCode = null;
        $pauseCampaign = false;

        foreach ($payloads as $index => $part) {
            if ($index > 0) {
                try {
                    $sender = $this->senderForOwner($ownerId, $smsNumber);
                } catch (Throwable) {
                    $failureCode ??= 'sender_number_not_assigned';
                    break;
                }
                $eligibility = $this->eligibility($ownerId, $smsNumber, [$recipient]);
                if ($eligibility !== 'eligible') {
                    $failureCode = $eligibility;
                    break;
                }
            }

            try {
                $response = $this->provider->sendMessage(
                    (string) $sender['ns_domain'],
                    (string) $sender['owner_ns_user'],
                    null,
                    $part['payload']
                );
                if ($part['type'] === 'mms') {
                    $providerMessageId = $this->responseMessageId($response);
                    if ($providerMessageId !== null) {
                        $this->recordCampaignProviderMessageId($job, $providerMessageId, $now);
                    }
                }
            } catch (NetSapiensException $exception) {
                $partFailure = $exception->httpStatus === 429
                    ? 'rate_limited'
                    : (($exception->httpStatus !== null && $exception->httpStatus >= 400 && $exception->httpStatus < 500)
                        ? 'provider_rejected'
                        : 'delivery_uncertain');
                if ($partFailure === 'delivery_uncertain') {
                    $pauseCampaign = true;
                }
                if ($failureCode === null || $partFailure === 'delivery_uncertain') {
                    $failureCode = $partFailure;
                }
            } catch (Throwable) {
                $failureCode = 'delivery_uncertain';
                $pauseCampaign = true;
            }
        }

        if ($failureCode !== null) {
            $status = $failureCode === 'recipient_opted_out' ? 'opted_out' : 'failed';
            $this->finishCampaignRecipient($job, $status, $failureCode, null, $now, $pauseCampaign, null, $providerMessageId);
            return $failureCode === 'delivery_uncertain' ? 'uncertain' : 'failed';
        }
        $this->finishCampaignRecipient(
            $job,
            'sent',
            null,
            $now->format('Y-m-d\TH:i:s\Z'),
            $now,
            false,
            null,
            $providerMessageId
        );
        return 'sent';
    }

    private function recordCampaignProviderMessageId(array $job, string $providerMessageId, DateTimeImmutable $now): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE campaign_recipients SET provider_message_id = COALESCE(provider_message_id, :provider_message_id),
                updated_at = :updated_at
             WHERE id = :recipient_id AND campaign_id = :campaign_id AND status = \'sending\'
                AND claim_token = :claim_token AND (provider_message_id IS NULL OR provider_message_id = :expected_message_id)'
        );
        $statement->execute([
            ':provider_message_id' => $providerMessageId,
            ':expected_message_id' => $providerMessageId,
            ':updated_at' => $now->format('Y-m-d\TH:i:s\Z'),
            ':recipient_id' => (int) $job['recipient_id'],
            ':campaign_id' => (int) $job['campaign_id'],
            ':claim_token' => (string) $job['claim_token'],
        ]);
    }

    private function separateLegacyScheduledMmsText(array $job, DateTimeImmutable $now): array
    {
        $attachments = $this->decodeAttachments((string) ($job['attachment_ids_json'] ?? '[]'));
        $body = trim((string) ($job['body'] ?? ''));
        if ($attachments === [] || $body === '') {
            return $job;
        }
        if (($job['source_message_id'] ?? null) !== null
            || ($job['auto_reply_rule_id'] ?? null) !== null
            || ($job['compliance_kind'] ?? null) !== null) {
            throw new \RuntimeException('An automated MMS cannot be separated from its associated reply event.');
        }

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $insert = $this->pdo->prepare(
                'INSERT INTO scheduled_messages (owner_user_id, sms_number, recipient_number, body, attachment_ids_json,
                    scheduled_at, timezone, status, attempts, max_lateness_seconds, created_at, updated_at,
                    message_type, recipients_json, session_id, idempotency_key, max_attempts, depends_on_id,
                    initiated_by_user_id, initiated_by_username)
                 VALUES (:owner_id, :sms_number, :recipient_number, :body, \'[]\', :scheduled_at, :timezone,
                    \'queued\', 0, :max_lateness, :created_at, :updated_at, \'sms\', :recipients_json,
                    :session_id, :idempotency_key, :max_attempts, :depends_on_id, :initiator_id, :initiator_username)'
            );
            $insert->execute([
                ':owner_id' => (int) $job['owner_user_id'],
                ':sms_number' => (string) $job['sms_number'],
                ':recipient_number' => (string) $job['recipient_number'],
                ':body' => $body,
                ':scheduled_at' => (string) $job['scheduled_at'],
                ':timezone' => (string) $job['timezone'],
                ':max_lateness' => max(0, (int) ($job['max_lateness_seconds'] ?? 86400)),
                ':created_at' => $now->format('Y-m-d\TH:i:s\Z'),
                ':updated_at' => $now->format('Y-m-d\TH:i:s\Z'),
                ':recipients_json' => (string) $job['recipients_json'],
                ':session_id' => is_string($job['session_id'] ?? null) ? (string) $job['session_id'] : null,
                ':idempotency_key' => bin2hex(random_bytes(32)),
                ':max_attempts' => max(1, (int) ($job['max_attempts'] ?? 5)),
                ':depends_on_id' => (int) $job['id'],
                ':initiator_id' => $job['initiated_by_user_id'] ?? null,
                ':initiator_username' => $job['initiated_by_username'] ?? null,
            ]);
            $update = $this->pdo->prepare(
                'UPDATE scheduled_messages SET body = \'\', message_type = \'mms\', updated_at = :updated_at
                 WHERE id = :id AND owner_user_id = :owner_id AND status = \'claimed\' AND claim_token = :claim_token'
            );
            $update->execute([
                ':updated_at' => $now->format('Y-m-d\TH:i:s\Z'),
                ':id' => (int) $job['id'],
                ':owner_id' => (int) $job['owner_user_id'],
                ':claim_token' => (string) $job['claim_token'],
            ]);
            if ($update->rowCount() !== 1) {
                throw new \RuntimeException('The claimed MMS changed before its text could be separated.');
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

        $job['body'] = '';
        $job['message_type'] = 'mms';
        return $job;
    }

    private function messagePayload(int $ownerId, array $job, array $recipients): array
    {
        $attachments = $this->decodeAttachments((string) $job['attachment_ids_json']);
        if (count($attachments) > 1) {
            throw new \RuntimeException('Multiple image attachments are unsupported.');
        }
        $payload = [
            'type' => $attachments === [] ? 'sms' : 'mms',
            'destination' => count($recipients) === 1 ? $recipients[0] : $recipients,
            'from-number' => (string) $job['sms_number'],
        ];
        // Keep typed text in its separate SMS job, outside the MMS media payload.
        if ($attachments === []) {
            $payload['message'] = (string) $job['body'];
        } else {
            $attachment = $this->media->attachmentForSend($ownerId, $attachments[0]);
            if ($attachment === null) {
                throw new \RuntimeException('The private image attachment is unavailable.');
            }
            $payload['data'] = base64_encode($attachment['bytes']);
            $payload['mime-type'] = $attachment['mime_type'];
            $payload['size'] = strlen($attachment['bytes']);
        }
        return $payload;
    }

    private function handleScheduledProviderFailure(
        array $job,
        NetSapiensException $exception,
        DateTimeImmutable $now,
        bool $allowRateLimitRetry = true
    ): string {
        $attempts = (int) $job['attempts'];
        $maximum = max(1, (int) $job['max_attempts']);
        if ($exception->httpStatus === 429) {
            if ($allowRateLimitRetry && $attempts < $maximum) {
                $retryAt = $now->modify('+' . $this->retryDelay($attempts) . ' seconds');
                $this->finishScheduled($job, 'queued', 'rate_limited', null, $now, $retryAt);
                return 'retried';
            }
            $this->finishScheduled($job, 'failed', 'rate_limited', null, $now);
            return 'failed';
        }
        if ($exception->httpStatus !== null && $exception->httpStatus >= 400 && $exception->httpStatus < 500) {
            $this->finishScheduled($job, 'failed', 'provider_rejected', null, $now);
            return 'failed';
        }
        $this->finishScheduled($job, 'failed', 'delivery_uncertain', null, $now);
        return 'uncertain';
    }

    private function handleCampaignProviderFailure(array $job, NetSapiensException $exception, DateTimeImmutable $now): string
    {
        $attempts = (int) $job['recipient_attempts'];
        $maximum = max(1, (int) $job['max_attempts']);
        if ($exception->httpStatus === 429) {
            if ($attempts < $maximum) {
                $retryAt = $now->modify('+' . $this->retryDelay($attempts) . ' seconds');
                $this->finishCampaignRecipient($job, 'queued', 'rate_limited', null, $now, false, $retryAt);
                return 'retried';
            }
            $this->finishCampaignRecipient($job, 'failed', 'rate_limited', null, $now, false);
            return 'failed';
        }
        if ($exception->httpStatus !== null && $exception->httpStatus >= 400 && $exception->httpStatus < 500) {
            $this->finishCampaignRecipient($job, 'failed', 'provider_rejected', null, $now, false);
            return 'failed';
        }
        $this->finishCampaignRecipient($job, 'failed', 'delivery_uncertain', null, $now, true);
        return 'uncertain';
    }

    private function finishScheduled(
        array $job,
        string $status,
        ?string $error,
        ?string $sentAt,
        DateTimeImmutable $now,
        ?DateTimeImmutable $retryAt = null,
        ?string $providerMessageId = null
    ): void {
        $schedule = $status === 'queued' && $retryAt !== null ? $retryAt->format('Y-m-d\TH:i:s\Z') : (string) $job['scheduled_at'];
        $statement = $this->pdo->prepare(
            'UPDATE scheduled_messages SET status = :status, scheduled_at = :scheduled_at, sent_at = :sent_at,
                last_error_code = :error, provider_message_id = COALESCE(:provider_message_id, provider_message_id),
                claimed_at = CASE WHEN :clear_claimed = 1 THEN NULL ELSE claimed_at END,
                claim_token = NULL, updated_at = :updated_at
             WHERE id = :id AND status = \'claimed\' AND claim_token = :claim_token'
        );
        $nowSql = $now->format('Y-m-d\TH:i:s\Z');
        $statement->execute([
            ':status' => $status,
            ':scheduled_at' => $schedule,
            ':sent_at' => $sentAt,
            ':error' => $error,
            ':provider_message_id' => $providerMessageId,
            ':clear_claimed' => $status === 'queued' ? 1 : 0,
            ':updated_at' => $nowSql,
            ':id' => (int) $job['id'],
            ':claim_token' => (string) $job['claim_token'],
        ]);
        if ($statement->rowCount() === 1) {
            $eventStatus = match ($status) {
                'sent' => 'sent',
                'queued' => 'queued',
                'cancelled' => 'cancelled',
                default => $error === 'delivery_uncertain' ? 'uncertain' : 'failed',
            };
            $event = $this->pdo->prepare(
                'UPDATE auto_reply_events SET status = :status, detail_code = :detail, updated_at = :now
                 WHERE owner_user_id = :owner AND scheduled_message_id = :scheduled'
            );
            $event->execute([
                ':status' => $eventStatus,
                ':detail' => $error,
                ':now' => $nowSql,
                ':owner' => (int) $job['owner_user_id'],
                ':scheduled' => (int) $job['id'],
            ]);
            if ($providerMessageId !== null && $providerMessageId !== '') {
                $this->linkScheduledProviderMessage($job, $providerMessageId);
            }
        }
    }

    private function deferScheduled(array $job, DateTimeImmutable $allowed, DateTimeImmutable $now): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE scheduled_messages SET status = \'queued\', scheduled_at = :scheduled_at,
                attempts = CASE WHEN attempts > 0 THEN attempts - 1 ELSE 0 END,
                last_error_code = NULL, claimed_at = NULL, claim_token = NULL, updated_at = :updated_at
             WHERE id = :id AND status = \'claimed\' AND claim_token = :claim_token'
        );
        $statement->execute([
            ':scheduled_at' => $allowed->format('Y-m-d\TH:i:s\Z'),
            ':updated_at' => $now->format('Y-m-d\TH:i:s\Z'),
            ':id' => (int) $job['id'],
            ':claim_token' => (string) $job['claim_token'],
        ]);
    }

    private function finishCampaignRecipient(
        array $job,
        string $recipientStatus,
        ?string $error,
        ?string $sentAt,
        DateTimeImmutable $now,
        bool $pauseCampaign,
        ?DateTimeImmutable $retryAt = null,
        ?string $providerMessageId = null
    ): void {
        $nowSql = $now->format('Y-m-d\TH:i:s\Z');
        $this->pdo->beginTransaction();
        try {
            $recipient = $this->pdo->prepare(
                'UPDATE campaign_recipients SET status = :status, sent_at = :sent_at, last_error_code = :error,
                    provider_message_id = COALESCE(:provider_message_id, provider_message_id),
                    next_attempt_at = :next_attempt_at,
                    claimed_at = CASE WHEN :clear_claimed = 1 THEN NULL ELSE claimed_at END,
                    claim_token = NULL, updated_at = :updated_at
                 WHERE id = :id AND status = \'sending\' AND claim_token = :claim_token'
            );
            $recipient->execute([
                ':status' => $recipientStatus,
                ':sent_at' => $sentAt,
                ':error' => $error,
                ':provider_message_id' => $providerMessageId,
                ':next_attempt_at' => $retryAt?->format('Y-m-d\TH:i:s\Z'),
                ':clear_claimed' => $recipientStatus === 'queued' ? 1 : 0,
                ':updated_at' => $nowSql,
                ':id' => (int) $job['recipient_id'],
                ':claim_token' => (string) $job['claim_token'],
            ]);
            if ($recipient->rowCount() !== 1) {
                $this->pdo->rollBack();
                return;
            }
            $campaignId = (int) $job['campaign_id'];
            $campaignQuery = $this->pdo->prepare('SELECT status, throttle_per_minute FROM campaigns WHERE id = :id LIMIT 1');
            $campaignQuery->execute([':id' => $campaignId]);
            $campaign = $campaignQuery->fetch();
            if (!is_array($campaign)) {
                $this->pdo->commit();
                return;
            }
            $remaining = $this->pdo->prepare(
                'SELECT COUNT(*) FROM campaign_recipients WHERE campaign_id = :id AND status IN (\'queued\', \'sending\')'
            );
            $remaining->execute([':id' => $campaignId]);
            $hasPending = (int) $remaining->fetchColumn() > 0;
            $currentStatus = (string) $campaign['status'];
            if ($pauseCampaign && !in_array($currentStatus, ['paused', 'cancelled'], true)) {
                $newStatus = 'paused';
                $nextSend = null;
            } elseif (in_array($currentStatus, ['paused', 'cancelled'], true)) {
                $newStatus = $currentStatus;
                $nextSend = null;
            } elseif (!$hasPending) {
                $newStatus = 'completed';
                $nextSend = null;
            } else {
                $newStatus = 'running';
                if ($retryAt !== null) {
                    $nextSend = $retryAt->format('Y-m-d\TH:i:s\Z');
                } else {
                    $interval = max(1, (int) ceil(60 / max(1, min(60, (int) $campaign['throttle_per_minute']))));
                    $nextSend = $now->modify('+' . $interval . ' seconds')->format('Y-m-d\TH:i:s\Z');
                }
            }
            $update = $this->pdo->prepare(
                'UPDATE campaigns SET status = :status, next_send_at = :next_send_at,
                    claim_token = NULL, updated_at = :updated_at WHERE id = :id AND claim_token = :claim_token'
            );
            $update->execute([
                ':status' => $newStatus,
                ':next_send_at' => $nextSend,
                ':updated_at' => $nowSql,
                ':id' => $campaignId,
                ':claim_token' => (string) $job['claim_token'],
            ]);
            if ($providerMessageId !== null && $providerMessageId !== '') {
                $this->linkCampaignProviderMessage($job, $providerMessageId);
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function deferCampaignRecipient(array $job, DateTimeImmutable $allowed, DateTimeImmutable $now): void
    {
        $nowSql = $now->format('Y-m-d\TH:i:s\Z');
        $this->pdo->beginTransaction();
        try {
            $recipient = $this->pdo->prepare(
                'UPDATE campaign_recipients SET status = \'queued\', attempts = CASE WHEN attempts > 0 THEN attempts - 1 ELSE 0 END,
                    next_attempt_at = :next_at, last_error_code = NULL, claimed_at = NULL, claim_token = NULL, updated_at = :now
                 WHERE id = :id AND status = \'sending\' AND claim_token = :claim_token'
            );
            $recipient->execute([
                ':next_at' => $allowed->format('Y-m-d\TH:i:s\Z'),
                ':now' => $nowSql,
                ':id' => (int) $job['recipient_id'],
                ':claim_token' => (string) $job['claim_token'],
            ]);
            if ($recipient->rowCount() !== 1) {
                $this->pdo->rollBack();
                return;
            }
            $campaign = $this->pdo->prepare(
                'UPDATE campaigns SET status = CASE WHEN status IN (\'paused\', \'cancelled\') THEN status ELSE \'running\' END,
                    next_send_at = CASE WHEN status IN (\'paused\', \'cancelled\') THEN next_send_at ELSE :next_at END,
                    claim_token = NULL, updated_at = :now WHERE id = :id AND claim_token = :claim_token'
            );
            $campaign->execute([
                ':next_at' => $allowed->format('Y-m-d\TH:i:s\Z'),
                ':now' => $nowSql,
                ':id' => (int) $job['campaign_id'],
                ':claim_token' => (string) $job['claim_token'],
            ]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function expireStaleClaims(DateTimeImmutable $now): void
    {
        $cutoff = $now->modify('-10 minutes')->format('Y-m-d\TH:i:s\Z');
        $nowSql = $now->format('Y-m-d\TH:i:s\Z');
        $scheduled = $this->pdo->prepare(
            'UPDATE scheduled_messages SET status = \'failed\', last_error_code = \'delivery_uncertain\',
                claim_token = NULL, updated_at = :now
             WHERE status = \'claimed\' AND claimed_at < :cutoff'
        );
        $scheduled->execute([':now' => $nowSql, ':cutoff' => $cutoff]);
        $uncertainEvents = $this->pdo->prepare(
            "UPDATE auto_reply_events SET status = 'uncertain', detail_code = 'delivery_uncertain', updated_at = :now
             WHERE scheduled_message_id IN (
                 SELECT id FROM scheduled_messages WHERE status = 'failed'
                   AND last_error_code = 'delivery_uncertain' AND claimed_at < :cutoff
             )"
        );
        $uncertainEvents->execute([':now' => $nowSql, ':cutoff' => $cutoff]);
        $campaignIds = $this->pdo->prepare(
            'SELECT DISTINCT campaign_id FROM campaign_recipients WHERE status = \'sending\' AND claimed_at < :cutoff'
        );
        $campaignIds->execute([':cutoff' => $cutoff]);
        $ids = array_map('intval', $campaignIds->fetchAll(PDO::FETCH_COLUMN));
        if ($ids === []) {
            return;
        }
        $recipients = $this->pdo->prepare(
            'UPDATE campaign_recipients SET status = \'failed\', last_error_code = \'delivery_uncertain\',
                claim_token = NULL, updated_at = :now WHERE status = \'sending\' AND claimed_at < :cutoff'
        );
        $recipients->execute([':now' => $nowSql, ':cutoff' => $cutoff]);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $pause = $this->pdo->prepare(
            'UPDATE campaigns SET status = CASE WHEN status IN (\'cancelled\') THEN status ELSE \'paused\' END,
                claim_token = NULL, next_send_at = NULL, updated_at = ? WHERE id IN (' . $placeholders . ')'
        );
        $pause->execute(array_merge([$nowSql], $ids));
    }

    private function senderForOwner(int $ownerId, string $smsNumber): array
    {
        foreach ($this->outbound->senderNumbers($ownerId) as $sender) {
            if ((string) $sender['ns_number'] === $smsNumber) {
                return $sender;
            }
        }
        throw new \RuntimeException('The sender number is not currently assigned to the provider identity.');
    }

    /** @param list<string> $recipients */
    private function eligibility(int $ownerId, string $smsNumber, array $recipients): string
    {
        foreach ($recipients as $recipient) {
            if ($this->outbound->consentState($ownerId, $smsNumber, $recipient)['opted_out']) {
                return 'recipient_opted_out';
            }
        }
        return 'eligible';
    }

    private function responseMessageId(array $response): ?string
    {
        foreach (['id', 'message-id', 'message_id'] as $key) {
            $value = $response[$key] ?? null;
            if (!is_string($value) && !is_int($value)) {
                continue;
            }
            $messageId = trim((string) $value);
            if ($messageId !== '' && strlen($messageId) <= 255) {
                return $messageId;
            }
        }
        return null;
    }

    private function cachedOutboundMessageId(int $ownerId, string $providerMessageId, ?string $sessionId = null): ?int
    {
        $query = $this->pdo->prepare(
            "SELECT id, session_id FROM messages
             WHERE owner_user_id = :owner_id AND ns_message_id = :provider_message_id
                AND direction = 'outbound' LIMIT 1"
        );
        $query->execute([':owner_id' => $ownerId, ':provider_message_id' => $providerMessageId]);
        $message = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($message)
            || ($sessionId !== null && $sessionId !== '' && (string) $message['session_id'] !== $sessionId)) {
            return null;
        }
        $messageId = filter_var($message['id'] ?? null, FILTER_VALIDATE_INT);
        return $messageId !== false && $messageId > 0 ? (int) $messageId : null;
    }

    private function linkScheduledProviderMessage(array $job, string $providerMessageId): void
    {
        $ownerId = (int) $job['owner_user_id'];
        $sessionId = is_string($job['session_id'] ?? null) && $job['session_id'] !== '' ? (string) $job['session_id'] : null;
        $messageId = $this->cachedOutboundMessageId($ownerId, $providerMessageId, $sessionId);
        if ($messageId === null) {
            return;
        }
        $update = $this->pdo->prepare(
            'UPDATE scheduled_messages SET message_id = :message_id
             WHERE id = :id AND owner_user_id = :owner_id
                AND (message_id IS NULL OR message_id = :expected_message_id)'
        );
        $update->execute([
            ':message_id' => $messageId,
            ':expected_message_id' => $messageId,
            ':id' => (int) $job['id'],
            ':owner_id' => $ownerId,
        ]);
        if ($update->rowCount() === 1 || (int) ($job['message_id'] ?? 0) === $messageId) {
            $this->media->linkToMessage($ownerId, $messageId, $this->decodeAttachments((string) ($job['attachment_ids_json'] ?? '[]')));
        }
    }

    private function linkCampaignProviderMessage(array $job, string $providerMessageId): void
    {
        $ownerId = (int) $job['owner_user_id'];
        $messageId = $this->cachedOutboundMessageId($ownerId, $providerMessageId);
        if ($messageId === null) {
            return;
        }
        $update = $this->pdo->prepare(
            'UPDATE campaign_recipients SET message_id = :message_id
             WHERE id = :recipient_id AND campaign_id = :campaign_id
                AND (message_id IS NULL OR message_id = :expected_message_id)
                AND EXISTS (SELECT 1 FROM campaigns c WHERE c.id = campaign_recipients.campaign_id AND c.owner_user_id = :owner_id)'
        );
        $update->execute([
            ':message_id' => $messageId,
            ':expected_message_id' => $messageId,
            ':recipient_id' => (int) $job['recipient_id'],
            ':campaign_id' => (int) $job['campaign_id'],
            ':owner_id' => $ownerId,
        ]);
        if ($update->rowCount() === 1 || (int) ($job['message_id'] ?? 0) === $messageId) {
            $this->media->linkToMessage($ownerId, $messageId, $this->decodeAttachments((string) ($job['attachment_ids_json'] ?? '[]')));
        }
    }

    /** @return list<string> */
    private function decodeRecipients(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded) || !array_is_list($decoded)) {
            return [];
        }
        $valid = [];
        foreach ($decoded as $number) {
            if (!is_string($number) || preg_match('/^\d{7,15}$/D', $number) !== 1) {
                return [];
            }
            $valid[] = $number;
        }
        return $valid;
    }

    /** @return list<int> */
    private function decodeAttachments(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded) || !array_is_list($decoded)) {
            return [];
        }
        $ids = [];
        foreach ($decoded as $id) {
            $valid = filter_var($id, FILTER_VALIDATE_INT);
            if ($valid === false || $valid < 1) {
                return [];
            }
            $ids[] = (int) $valid;
        }
        return $ids;
    }

    private function retryDelay(int $attempt): int
    {
        return min(900, 30 * (2 ** max(0, min(5, $attempt - 1))));
    }

    private function countOutcome(array &$result, string $outcome): void
    {
        if (isset($result[$outcome])) {
            $result[$outcome]++;
        }
    }
}
