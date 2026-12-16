<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use SmsApp\Support\HttpException;

/** Opt-in queue management for owner-scoped inbound-message email notifications. */
final class NotificationService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array{email_enabled:bool,email:string,queued:int,failed:int,uncertain:int} */
    public function preferences(int $ownerId): array
    {
        $query = $this->pdo->prepare(
            "SELECT u.email, COALESCE(p.email_enabled, 0) AS email_enabled,
                (SELECT COUNT(*) FROM smtp_notifications n WHERE n.owner_user_id = u.id AND n.status IN ('queued', 'claimed')) AS queued,
                (SELECT COUNT(*) FROM smtp_notifications n WHERE n.owner_user_id = u.id AND n.status = 'failed') AS failed,
                (SELECT COUNT(*) FROM smtp_notifications n WHERE n.owner_user_id = u.id AND n.status = 'uncertain') AS uncertain
             FROM users u LEFT JOIN notification_preferences p ON p.owner_user_id = u.id
             WHERE u.id = :owner_id AND u.status = 'active' LIMIT 1"
        );
        $query->execute([':owner_id' => $ownerId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new HttpException(404, 'notification_account_not_found', 'The notification account could not be found.');
        }
        return [
            'email_enabled' => (int) $row['email_enabled'] === 1,
            'email' => (string) $row['email'],
            'queued' => (int) $row['queued'],
            'failed' => (int) $row['failed'],
            'uncertain' => (int) $row['uncertain'],
        ];
    }

    public function savePreferences(int $ownerId, bool $enabled): void
    {
        if ($enabled) {
            $emailQuery = $this->pdo->prepare('SELECT email FROM users WHERE id = :owner_id AND status = \'active\' LIMIT 1');
            $emailQuery->execute([':owner_id' => $ownerId]);
            $email = $emailQuery->fetchColumn();
            if (!is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                throw new HttpException(422, 'notification_email_invalid', 'Ask an administrator to add a valid email address to your account before enabling notifications.');
            }
        }
        $now = self::utcNow();
        $upsert = $this->pdo->prepare(
            'INSERT INTO notification_preferences (owner_user_id, email_enabled, created_at, updated_at)
             VALUES (:owner_id, :enabled, :created_at, :updated_at)
             ON CONFLICT(owner_user_id) DO UPDATE SET email_enabled = excluded.email_enabled, updated_at = excluded.updated_at'
        );
        $upsert->execute([
            ':owner_id' => $ownerId,
            ':enabled' => $enabled ? 1 : 0,
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
        if (!$enabled) {
            $cancel = $this->pdo->prepare(
                "UPDATE smtp_notifications SET status = 'cancelled', claim_token = NULL, claimed_at = NULL,
                    updated_at = :updated_at
                 WHERE owner_user_id = :owner_id AND status = 'queued'"
            );
            $cancel->execute([':updated_at' => $now, ':owner_id' => $ownerId]);
        }
    }

    /** Queue only newly inserted inbound provider messages; unique owner/message keys deduplicate retries. */
    public function queueForInbound(int $ownerId, int $messageId): bool
    {
        $eligibility = $this->pdo->prepare(
            "SELECT u.email
             FROM users u JOIN notification_preferences p ON p.owner_user_id = u.id
             WHERE u.id = :owner_id AND u.status = 'active' AND p.email_enabled = 1 LIMIT 1"
        );
        $eligibility->execute([':owner_id' => $ownerId]);
        $email = $eligibility->fetchColumn();
        if (!is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        $now = self::utcNow();
        $insert = $this->pdo->prepare(
            "INSERT OR IGNORE INTO smtp_notifications
                (owner_user_id, message_id, status, attempts, retry_count, next_attempt_at, created_at, updated_at)
             SELECT :owner_id, m.id, 'queued', 0, 0, :next_attempt, :created_at, :updated_at
             FROM messages m WHERE m.id = :message_id AND m.owner_user_id = :message_owner
               AND m.direction = 'inbound' AND m.deleted_at IS NULL"
        );
        $insert->execute([
            ':owner_id' => $ownerId,
            ':next_attempt' => $now,
            ':created_at' => $now,
            ':updated_at' => $now,
            ':message_id' => $messageId,
            ':message_owner' => $ownerId,
        ]);
        return $insert->rowCount() === 1;
    }

    /** @return list<array<string,mixed>> */
    public function recent(int $ownerId, int $limit = 30): array
    {
        $limit = max(1, min(50, $limit));
        $query = $this->pdo->prepare(
            'SELECT n.id, n.status, n.attempts, n.retry_count, n.next_attempt_at, n.sent_at,
                    n.last_error_code, n.created_at, m.occurred_at, s.session_name, s.remote, s.smsani
             FROM smtp_notifications n
             JOIN messages m ON m.id = n.message_id AND m.owner_user_id = n.owner_user_id
             JOIN sessions_cache s ON s.owner_user_id = m.owner_user_id AND s.session_id = m.session_id
             WHERE n.owner_user_id = :owner_id ORDER BY n.id DESC LIMIT :limit'
        );
        $query->bindValue(':owner_id', $ownerId, PDO::PARAM_INT);
        $query->bindValue(':limit', $limit, PDO::PARAM_INT);
        $query->execute();
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        return is_array($rows) ? $rows : [];
    }

    public function retry(int $ownerId, int $notificationId, bool $confirmUncertain): void
    {
        $query = $this->pdo->prepare(
            'SELECT status, retry_count FROM smtp_notifications WHERE id = :id AND owner_user_id = :owner_id LIMIT 1'
        );
        $query->execute([':id' => $notificationId, ':owner_id' => $ownerId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new HttpException(404, 'notification_not_found', 'That notification could not be found.');
        }
        $status = (string) $row['status'];
        if (!in_array($status, ['failed', 'uncertain'], true)) {
            throw new HttpException(409, 'notification_not_retryable', 'Only failed or uncertain notifications can be retried.');
        }
        if ($status === 'uncertain' && !$confirmUncertain) {
            throw new HttpException(409, 'notification_retry_confirmation_required', 'This email may already have been delivered. Confirm that a duplicate email is acceptable before retrying.');
        }
        if ((int) $row['retry_count'] >= 5) {
            throw new HttpException(409, 'notification_retry_limit', 'This notification has reached the manual retry limit.');
        }
        $prefs = $this->preferences($ownerId);
        if (!$prefs['email_enabled']) {
            throw new HttpException(409, 'notifications_disabled', 'Enable email notifications before retrying this delivery.');
        }
        $update = $this->pdo->prepare(
            "UPDATE smtp_notifications SET status = 'queued', attempts = 0, retry_count = retry_count + 1,
                next_attempt_at = :next_attempt_at, claimed_at = NULL, claim_token = NULL,
                sent_at = NULL, last_error_code = NULL, updated_at = :updated_at
             WHERE id = :id AND owner_user_id = :owner_id AND status = :old_status"
        );
        $now = self::utcNow();
        $update->execute([
            ':next_attempt_at' => $now,
            ':updated_at' => $now,
            ':id' => $notificationId,
            ':owner_id' => $ownerId,
            ':old_status' => $status,
        ]);
        if ($update->rowCount() !== 1) {
            throw new HttpException(409, 'notification_not_retryable', 'The notification changed. Refresh the page and try again.');
        }
    }

    public static function utcNow(): string
    {
        return gmdate('Y-m-d\\TH:i:s\\Z');
    }
}
