<?php
declare(strict_types=1);

namespace SmsApp\Administration;

use PDO;
use RuntimeException;

/**
 * Assignment primitives for the future shared inbox. Not exposed to users yet.
 * The caller must authorize the actor, start a transaction and write an audit
 * record in that transaction. These methods alone do not secure inbox access.
 */
final class SharedNumberAssignments
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Return true for a new assignment, false if already assigned. */
    public function assign(int $userId, int $numberId, int $actorId, string $now): bool
    {
        $this->requireTransaction();
        $eligible = $this->pdo->prepare(
            "SELECT 1 FROM users u
             JOIN user_ns_links l ON l.user_id = u.id
             JOIN provider_identity_memberships m ON m.user_id = u.id
             JOIN provider_identities i ON i.id = m.identity_id
             JOIN sms_numbers n ON n.id = :number_id
             WHERE u.id = :user_id AND u.status = 'active'
               AND i.ns_user = l.ns_user AND i.ns_domain = l.ns_domain
               AND n.owner_ns_user = i.ns_user AND n.ns_domain = i.ns_domain
             LIMIT 1"
        );
        $eligible->execute([':user_id' => $userId, ':number_id' => $numberId]);
        if ($eligible->fetchColumn() === false) {
            throw new RuntimeException('The user and number do not have a matching active account and provider identity.');
        }
        $insert = $this->pdo->prepare(
            'INSERT INTO user_numbers (user_id, sms_number_id, assigned_by, assigned_at)
             VALUES (:user_id, :number_id, :actor_id, :assigned_at)
             ON CONFLICT(user_id, sms_number_id) DO NOTHING'
        );
        $insert->execute([':user_id' => $userId, ':number_id' => $numberId, ':actor_id' => $actorId, ':assigned_at' => $now]);
        return $insert->rowCount() === 1;
    }

    /** Remove only this assignment; inbox authorization must also enforce revocation. */
    public function revoke(int $userId, int $numberId): bool
    {
        $this->requireTransaction();
        $delete = $this->pdo->prepare('DELETE FROM user_numbers WHERE user_id = :user_id AND sms_number_id = :number_id');
        $delete->execute([':user_id' => $userId, ':number_id' => $numberId]);
        return $delete->rowCount() === 1;
    }

    private function requireTransaction(): void
    {
        if (!$this->pdo->inTransaction()) {
            throw new RuntimeException('Assignment changes require a transaction and audit record.');
        }
    }
}
