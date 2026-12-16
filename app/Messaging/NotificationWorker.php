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
                $html = $this->htmlBody($snapshot, $this->publicUrl);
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
    private function htmlBody(array $snapshot, string $publicUrl): string
    {
        $esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $title = $esc((string) $snapshot['title']);
        $participants = array_map($esc, $snapshot['participants']);
        $html = '<!doctype html><html><body><h1>New message in ' . $title . '</h1><p><strong>Group participants:</strong> '
            . ($participants === [] ? 'Not recorded' : implode(', ', $participants)) . '</p><ol>';
        foreach ($snapshot['messages'] as $message) {
            $html .= '<li><p><time>' . $esc((string) $message['occurred_at']) . '</time> · '
                . $esc(strtoupper((string) $message['direction'])) . ' · ' . $esc(strtoupper((string) $message['type']))
                . ' · ' . $esc((string) $message['status']) . '</p><p>From ' . $esc((string) $message['from_num'])
                . ' to ' . $esc((string) $message['to_num']) . '</p><blockquote>'
                . nl2br($esc((string) ($message['text'] !== '' ? $message['text'] : '[No text content]')))
                . '</blockquote>';
            if ((string) $message['media_type'] !== '') {
                $html .= '<p>Media: ' . $esc((string) $message['media_type']) . ' (' . (int) $message['media_size'] . ' bytes)</p>';
            }
            foreach ($message['media_files'] as $media) {
                $url = $publicUrl === '' ? '' : rtrim($publicUrl, '/') . '/app/media/' . (int) $media['id'] . '/download';
                if ($url !== '') {
                    $html .= '<p><a href="' . $esc($url) . '">Open secure attachment: ' . $esc((string) $media['original_name']) . '</a></p>';
                }
            }
            $html .= '</li>';
        }
        return $html . '</ol><p>Sign in to SMSApp to view the full conversation and its protected media.</p></body></html>';
    }

    private function mailHeader(string $value): string
    {
        return substr(trim(preg_replace('/[\x00-\x1F\x7F]/', '', $value) ?? ''), 0, 150);
    }
}
