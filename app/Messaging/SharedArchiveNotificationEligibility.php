<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use SmsApp\Support\HttpException;
use Throwable;

/**
 * Fixture-only point-in-time eligibility for archived inbound messages.
 * Not a queue, delivery authorization, event deduplicator, or live SMTP path.
 */
final class SharedArchiveNotificationEligibility
{
    private const MAX_CANDIDATES = 1000;
    private readonly SharedArchiveReader $access;

    public function __construct(private readonly PDO $pdo)
    {
        $this->access = new SharedArchiveReader($pdo);
    }

    /** @return list<array{user_id:int,email:string}> */
    public function recipients(int $messageId): array
    {
        return $this->eligible($messageId, null);
    }

    /**
     * Point-in-time recheck for one recipient; does not lock eligibility across delivery.
     * @return array{user_id:int,email:string}|null
     */
    public function recipient(int $messageId, int $userId): ?array
    {
        if ($userId < 1) {
            return null;
        }
        $recipients = $this->eligible($messageId, $userId);
        return $recipients[0] ?? null;
    }

    /** @return list<array{user_id:int,email:string}> */
    private function eligible(int $messageId, ?int $onlyUserId): array
    {
        if ($messageId < 1) {
            return [];
        }
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $anchor = $this->pdo->prepare(
                "SELECT c.id AS conversation_id, c.identity_id, c.sms_number_id
                 FROM shared_messages m JOIN shared_conversations c ON c.id = m.conversation_id
                 WHERE m.id = :id AND m.direction = 'inbound' AND m.deleted_at IS NULL
                   AND c.local_deleted_at IS NULL AND c.remote_deleted_at IS NULL LIMIT 1"
            );
            $anchor->execute([':id' => $messageId]);
            $message = $anchor->fetch(PDO::FETCH_ASSOC);
            $result = [];
            if (is_array($message)) {
                $userFilter = $onlyUserId === null ? '' : ' AND u.id = :user_id';
                $query = $this->pdo->prepare(
                    "SELECT u.id, u.email FROM provider_identity_memberships m
                     JOIN users u ON u.id = m.user_id AND u.status = 'active'
                     JOIN notification_preferences p ON p.owner_user_id = u.id AND p.email_enabled = 1
                     JOIN user_numbers un ON un.user_id = u.id AND un.sms_number_id = :number_id
                     WHERE m.identity_id = :identity_id" . $userFilter .
                    ' ORDER BY u.id LIMIT ' . (self::MAX_CANDIDATES + 1)
                );
                $query->bindValue(':number_id', (int) $message['sms_number_id'], PDO::PARAM_INT);
                $query->bindValue(':identity_id', (int) $message['identity_id'], PDO::PARAM_INT);
                if ($onlyUserId !== null) {
                    $query->bindValue(':user_id', $onlyUserId, PDO::PARAM_INT);
                }
                $query->execute();
                $candidates = $query->fetchAll(PDO::FETCH_ASSOC);
                if (count($candidates) > self::MAX_CANDIDATES) {
                    throw new HttpException(503, 'shared_notification_candidate_limit', 'Notification eligibility cannot be safely determined yet.');
                }
                foreach ($candidates as $candidate) {
                    $email = (string) $candidate['email'];
                    $userId = (int) $candidate['id'];
                    if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false
                        && $this->access->resolveAccess($userId, (int) $message['conversation_id']) !== null) {
                        $result[] = ['user_id' => $userId, 'email' => $email];
                    }
                }
            }
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
            return $result;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }
}
