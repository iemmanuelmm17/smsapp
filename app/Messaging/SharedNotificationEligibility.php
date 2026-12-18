<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use Throwable;

/**
 * Identify current eligible recipients for a shared inbound message.
 * Not wired to the existing owner-scoped SMTP queue or worker.
 */
final class SharedNotificationEligibility
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<array{user_id:int,email:string}> */
    public function recipients(int $ownerId, int $messageId): array
    {
        if ($ownerId < 1 || $messageId < 1) return [];
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            $anchor = $this->pdo->prepare(
                "SELECT m.session_id, i.id AS identity_id
                 FROM messages m
                 JOIN sessions_cache s ON s.owner_user_id = m.owner_user_id AND s.session_id = m.session_id
                 JOIN user_ns_links l ON l.user_id = m.owner_user_id
                 JOIN provider_identity_memberships om ON om.user_id = m.owner_user_id
                 JOIN provider_identities i ON i.id = om.identity_id
                 WHERE m.id = :message_id AND m.owner_user_id = :owner_id
                   AND m.direction = 'inbound' AND m.deleted_at IS NULL
                   AND s.local_deleted_at IS NULL AND s.remote_deleted_at IS NULL
                   AND l.ns_user = i.ns_user AND l.ns_domain = i.ns_domain AND s.ns_domain = i.ns_domain LIMIT 1"
            );
            $anchor->execute([':owner_id' => $ownerId, ':message_id' => $messageId]);
            $message = $anchor->fetch(PDO::FETCH_ASSOC);
            $result = [];
            if (is_array($message)) {
                $candidates = $this->pdo->prepare(
                    "SELECT u.id, u.email FROM provider_identity_memberships m
                     JOIN users u ON u.id = m.user_id AND u.status = 'active'
                     JOIN notification_preferences p ON p.owner_user_id = u.id AND p.email_enabled = 1
                     WHERE m.identity_id = :identity_id ORDER BY u.id"
                );
                $candidates->execute([':identity_id' => (int) $message['identity_id']]);
                $access = new SharedConversationAccess($this->pdo);
                while ($candidate = $candidates->fetch(PDO::FETCH_ASSOC)) {
                    $email = (string) $candidate['email'];
                    $userId = (int) $candidate['id'];
                    if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false
                        && $access->resolve($userId, $ownerId, (string) $message['session_id']) !== null) {
                        $result[] = ['user_id' => $userId, 'email' => $email];
                    }
                }
            }
            if ($ownsTransaction) $this->pdo->commit();
            return $result;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }
}
