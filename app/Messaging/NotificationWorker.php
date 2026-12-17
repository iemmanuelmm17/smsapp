<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use SmsApp\Support\Logger;
use Throwable;

/** Bounded SMTP notification worker; claims are transactional and uncertain sends are never replayed automatically. */
final class NotificationWorker
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ConversationExportService $exports,
        private readonly SmtpTransport $transport,
        private readonly array $smtpSettings,
        private readonly string $publicUrl,
        private readonly ?Logger $logger = null
    ) {
    }

    /** @return array{claimed:int,sent:int,retried:int,failed:int,uncertain:int,skipped:int} */
    public function run(int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));
        $result = ['claimed' => 0, 'sent' => 0, 'retried' => 0, 'failed' => 0, 'uncertain' => 0, 'skipped' => 0];
        $this->cancelIneligibleQueued();
        $this->releaseStaleClaims();
        for ($i = 0; $i < $limit; $i++) {
            $job = $this->claimOne();
            if ($job === null) {
                break;
            }
            $result['claimed']++;
            $sendStarted = false;
            try {
                $snapshot = $this->exports->notificationSnapshot((int) $job['owner_user_id'], (int) $job['message_id']);
                if ($snapshot === null) {
                    $this->finish((int) $job['id'], (string) $job['claim_token'], 'cancelled', 'message_unavailable');
                    $result['skipped']++;
                    continue;
                }
                $recipient = (string) $job['email'];
                if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
                    $this->finish((int) $job['id'], (string) $job['claim_token'], 'failed', 'invalid_recipient');
                    $result['failed']++;
                    continue;
                }
                $subject = 'New message in ' . $this->mailHeader((string) $snapshot['title']);
                $plain = $this->exports->text($snapshot, $this->publicUrl);
                $html = $this->htmlBody($snapshot, $this->publicUrl, (int) $job['owner_user_id'], (int) $job['message_id']);
                $sendStarted = true;
                $this->transport->send($this->smtpSettings, $recipient, $subject, $plain, $html);
                $this->finish((int) $job['id'], (string) $job['claim_token'], 'sent', null);
                $result['sent']++;
            } catch (Throwable $exception) {
                $code = $this->errorCode($exception);
                if (!$sendStarted) {
                    $this->finish((int) $job['id'], (string) $job['claim_token'], 'failed', $code);
                    $result['failed']++;
                } elseif ($this->isDefinitivePreDataFailure($code)) {
                    if ($this->scheduleRetry((int) $job['id'], (string) $job['claim_token'], $code, (int) $job['attempts'])) {
                        $result['retried']++;
                    } else {
                        $result['failed']++;
                    }
                } else {
                    $this->finish((int) $job['id'], (string) $job['claim_token'], 'uncertain', $code);
                    $result['uncertain']++;
                }
                $this->logger?->error('SMTP notification delivery failed.', [
                    'notification_id' => (int) $job['id'],
                    'error_code' => $code,
                ]);
            }
        }
        return $result;
    }

    /** @return array<string,mixed>|null */
    private function claimOne(): ?array
    {
        $this->pdo->beginTransaction();
        try {
            $now = NotificationService::utcNow();
            $query = $this->pdo->prepare(
                "SELECT n.id, n.owner_user_id, n.message_id, n.attempts, u.email
                 FROM smtp_notifications n
                 JOIN users u ON u.id = n.owner_user_id AND u.status = 'active'
                 JOIN notification_preferences p ON p.owner_user_id = u.id AND p.email_enabled = 1
                 JOIN messages m ON m.id = n.message_id AND m.owner_user_id = n.owner_user_id
                    AND m.direction = 'inbound' AND m.deleted_at IS NULL
                 JOIN sessions_cache s ON s.owner_user_id = m.owner_user_id AND s.session_id = m.session_id
                    AND s.local_deleted_at IS NULL AND s.remote_deleted_at IS NULL
                 WHERE n.status = 'queued' AND n.next_attempt_at <= :now
                 ORDER BY n.next_attempt_at, n.id LIMIT 1"
            );
            $query->execute([':now' => $now]);
            $job = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($job)) {
                $this->pdo->commit();
                return null;
            }
            $token = bin2hex(random_bytes(24));
            $claim = $this->pdo->prepare(
                "UPDATE smtp_notifications SET status = 'claimed', attempts = attempts + 1,
                    claimed_at = :claimed_at, claim_token = :claim_token, updated_at = :updated_at
                 WHERE id = :id AND status = 'queued'"
            );
            $claim->execute([
                ':claimed_at' => $now,
                ':claim_token' => $token,
                ':updated_at' => $now,
                ':id' => (int) $job['id'],
            ]);
            if ($claim->rowCount() !== 1) {
                $this->pdo->commit();
                return null;
            }
            $this->pdo->commit();
            $job['claim_token'] = $token;
            $job['attempts'] = (int) $job['attempts'] + 1;
            return $job;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function scheduleRetry(int $id, string $token, string $code, int $attempts): bool
    {
        $now = NotificationService::utcNow();
        if ($attempts >= 3) {
            $this->finish($id, $token, 'failed', $code);
            return false;
        }
        $delay = min(3600, 60 * (2 ** max(0, $attempts - 1)));
        $next = gmdate('Y-m-d\\TH:i:s\\Z', time() + $delay);
        $update = $this->pdo->prepare(
            "UPDATE smtp_notifications SET status = 'queued', next_attempt_at = :next_attempt_at,
                claimed_at = NULL, claim_token = NULL, last_error_code = :error_code, updated_at = :updated_at
             WHERE id = :id AND status = 'claimed' AND claim_token = :claim_token"
        );
        $update->execute([
            ':next_attempt_at' => $next,
            ':error_code' => $code,
            ':updated_at' => $now,
            ':id' => $id,
            ':claim_token' => $token,
        ]);
        return $update->rowCount() === 1;
    }

    private function finish(int $id, string $token, string $status, ?string $code): void
    {
        $now = NotificationService::utcNow();
        $update = $this->pdo->prepare(
            'UPDATE smtp_notifications SET status = :status, sent_at = :sent_at,
                claimed_at = NULL, claim_token = NULL, last_error_code = :error_code, updated_at = :updated_at
             WHERE id = :id AND status = \'claimed\' AND claim_token = :claim_token'
        );
        $update->execute([
            ':status' => $status,
            ':sent_at' => $status === 'sent' ? $now : null,
            ':error_code' => $code,
            ':updated_at' => $now,
            ':id' => $id,
            ':claim_token' => $token,
        ]);
    }

    private function cancelIneligibleQueued(): void
    {
        $now = NotificationService::utcNow();
        $update = $this->pdo->prepare(
            "UPDATE smtp_notifications SET status = 'cancelled', claim_token = NULL, claimed_at = NULL,
                last_error_code = 'notification_no_longer_eligible', updated_at = :updated_at
             WHERE status = 'queued' AND (
                NOT EXISTS (
                    SELECT 1 FROM users u JOIN notification_preferences p ON p.owner_user_id = u.id
                    WHERE u.id = smtp_notifications.owner_user_id AND u.status = 'active' AND p.email_enabled = 1
                ) OR NOT EXISTS (
                    SELECT 1 FROM messages m JOIN sessions_cache s
                      ON s.owner_user_id = m.owner_user_id AND s.session_id = m.session_id
                    WHERE m.id = smtp_notifications.message_id AND m.owner_user_id = smtp_notifications.owner_user_id
                      AND m.direction = 'inbound' AND m.deleted_at IS NULL
                      AND s.local_deleted_at IS NULL AND s.remote_deleted_at IS NULL
                )
             )"
        );
        $update->execute([':updated_at' => $now]);
    }

    private function releaseStaleClaims(): void
    {
        $cutoff = gmdate('Y-m-d\\TH:i:s\\Z', time() - 180);
        $now = NotificationService::utcNow();
        $update = $this->pdo->prepare(
            "UPDATE smtp_notifications SET status = 'uncertain', claim_token = NULL, claimed_at = NULL,
                last_error_code = 'worker_claim_expired', updated_at = :updated_at
             WHERE status = 'claimed' AND claimed_at < :cutoff"
        );
        $update->execute([':updated_at' => $now, ':cutoff' => $cutoff]);
    }

    private function errorCode(Throwable $exception): string
    {
        $message = $exception->getMessage();
        if (preg_match('/^smtp_[a-z0-9_]+$/', $message) === 1) {
            return $message;
        }
        return 'delivery_error';
    }

    private function isDefinitivePreDataFailure(string $code): bool
    {
        return $code !== 'smtp_delivery_uncertain'
            && ($code === 'smtp_connect_failed'
                || $code === 'smtp_connection_closed'
                || $code === 'smtp_read_failed'
                || $code === 'smtp_timeout'
                || $code === 'smtp_tls_failed'
                || $code === 'smtp_write_failed'
                || str_starts_with($code, 'smtp_rejected_'));
    }

    /** @param array<string,mixed> $snapshot */
    private function htmlBody(array $snapshot, string $publicUrl, int $ownerId, int $messageId): string
    {
        $esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $anchor = null;
        foreach ($snapshot['messages'] as $candidate) {
            if ((int) ($candidate['id'] ?? 0) === $messageId) { $anchor = $candidate; break; }
        }
        $senderNumber = trim((string) ($anchor['from_num'] ?? ''));
        $recipientNumber = trim((string) ($snapshot['session']['smsani'] ?? ''));
        if ($recipientNumber === '') $recipientNumber = trim((string) ($anchor['to_num'] ?? ''));
        $normalizeNumber = static function (string $value): string {
            if ($value === '' || preg_match('/[^0-9+().\s-]/', $value)) return '';
            $digits = preg_replace('/\D+/', '', $value) ?? '';
            return strlen($digits) === 11 && str_starts_with($digits, '1') ? substr($digits, 1) : $digits;
        };
        if ($senderNumber === '' || ($normalizeNumber($senderNumber) !== '' && $normalizeNumber($senderNumber) === $normalizeNumber($recipientNumber))) {
            $senderNumber = trim((string) ($snapshot['session']['remote'] ?? ''));
        }
        $contactName = (new ContactNameResolver($this->pdo))->nameForNumber($ownerId, $senderNumber);
        $senderLabel = $contactName !== '' ? $contactName : ($senderNumber !== '' ? $senderNumber : 'a contact');
        $participants = array_map($esc, $snapshot['participants']);
        $sessionId = (string) ($snapshot['session']['session_id'] ?? '');
        $inboxUrl = $publicUrl !== '' && $sessionId !== ''
            ? rtrim($publicUrl, '/') . '/app/inbox?' . http_build_query(['session' => $sessionId], '', '&', PHP_QUERY_RFC3986)
            : '';

        // Inline styles and presentation tables are intentionally used for email clients,
        // including clients that ignore embedded stylesheets and modern layout features.
        $html = '<!doctype html><html><head><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta http-equiv="Content-Type" content="text/html; charset=UTF-8"><title>New message</title></head>'
            . '<body style="margin:0;padding:0;background-color:#eef2f7;font-family:Arial,Helvetica,sans-serif;color:#17243a;">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#eef2f7;"><tr><td align="center" style="padding:28px 12px;">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:600px;background-color:#ffffff;border:1px solid #dce4ef;border-radius:16px;">'
            . '<tr><td style="padding:24px 24px 20px;background-color:#142c4a;color:#ffffff;border-radius:15px 15px 0 0;">'
            . '<p style="margin:0 0 8px;font-size:11px;font-weight:bold;letter-spacing:1.4px;text-transform:uppercase;color:#93dcd3;">SMSApp &nbsp;·&nbsp; New message</p>'
            . '<p style="margin:0 0 7px;color:#c5d5e8;font-size:13px;">You have a new message from</p>'
            . '<h1 style="margin:0;font-size:24px;line-height:1.3;overflow-wrap:anywhere;">' . $esc($senderLabel) . '</h1>'
            . ($contactName !== '' && $senderNumber !== '' ? '<p style="margin:4px 0 0;color:#c5d5e8;font-size:13px;">' . $esc($senderNumber) . '</p>' : '')
            . '<p style="margin:10px 0 0;color:#c5d5e8;font-size:13px;line-height:1.5;">Sent to: ' . $esc($recipientNumber !== '' ? $recipientNumber : 'Number unavailable') . '</p>'
            . '</td></tr>';
        if ($participants !== []) {
            $html .= '<tr><td style="padding:14px 24px;border-bottom:1px solid #e5ebf2;color:#64748b;font-size:12px;line-height:1.5;">'
                . '<strong style="color:#35465d;">Participants:</strong> ' . implode(', ', $participants) . '</td></tr>';
        }
        $html .= '<tr><td style="padding:20px 16px;background-color:#f6f8fc;">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">';
        foreach ($snapshot['messages'] as $message) {
            $outbound = strtolower((string) $message['direction']) === 'outbound';
            $align = $outbound ? 'right' : 'left';
            $bubbleColor = $outbound ? '#dbeafe' : '#ffffff';
            $sender = $outbound ? 'You' : trim((string) $message['from_num']);
            if ($sender === '') {
                $sender = $outbound ? 'You' : 'Contact';
            }
            $html .= '<tr><td align="' . $align . '" style="padding:0 0 14px;">'
                . '<table role="presentation" cellspacing="0" cellpadding="0" border="0" style="max-width:85%;"><tr><td align="' . $align . '" style="padding:0 4px 5px;color:#64748b;font-size:11px;line-height:1.4;">'
                . '<strong>' . $esc($sender) . '</strong> &nbsp;·&nbsp; ' . $esc((string) $message['occurred_at'])
                . '</td></tr><tr><td style="padding:12px 15px;background-color:' . $bubbleColor . ';border:1px solid #dbe5f0;border-radius:14px;color:#17243a;font-size:14px;line-height:1.55;word-break:break-word;">'
                . nl2br($esc((string) ($message['text'] !== '' ? $message['text'] : '[No text content]')));
            if ((string) $message['media_type'] !== '') {
                $html .= '<p style="margin:10px 0 0;color:#516176;font-size:12px;">Attachment: ' . $esc((string) $message['media_type']) . ' (' . (int) $message['media_size'] . ' bytes)</p>';
            }
            foreach ($message['media_files'] as $media) {
                $url = $publicUrl === '' ? '' : rtrim($publicUrl, '/') . '/app/media/' . (int) $media['id'] . '/download';
                if ($url !== '') {
                    $html .= '<p style="margin:10px 0 0;font-size:12px;"><a style="color:#245bb5;text-decoration:underline;" href="' . $esc($url) . '">Open secure attachment: ' . $esc((string) $media['original_name']) . '</a></p>';
                }
            }
            $html .= '</td></tr><tr><td align="' . $align . '" style="padding:5px 4px 0;color:#74849a;font-size:10px;line-height:1.4;">'
                . $esc(strtoupper((string) $message['type'])) . ' &nbsp;·&nbsp; ' . $esc($outbound ? ((string) $message['status'] !== 'unknown' ? (string) $message['status'] : 'Status unavailable') : 'Received')
                . '</td></tr></table></td></tr>';
        }
        $html .= '</table></td></tr><tr><td align="center" style="padding:22px 24px;">';
        if ($inboxUrl !== '') {
            $html .= '<a href="' . $esc($inboxUrl) . '" style="display:inline-block;padding:12px 22px;background-color:#2563c9;border-radius:9px;color:#ffffff;font-size:13px;font-weight:bold;text-decoration:none;">Open conversation</a>';
        }
        return $html . '<p style="margin:14px 0 0;color:#74849a;font-size:12px;line-height:1.5;">Sign in to SMSApp to view the full conversation and protected attachments.</p>'
            . '</td></tr></table><p style="margin:16px 0 0;color:#8a99ab;font-size:11px;">You are receiving this email because message notifications are enabled.</p>'
            . '</td></tr></table></body></html>';

    }

    private function mailHeader(string $value): string
    {
        return substr(trim(preg_replace('/[\x00-\x1F\x7F]/', '', $value) ?? ''), 0, 150);
    }
}
