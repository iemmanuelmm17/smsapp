<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;

/**
 * Future many-identity sender authorization. Not wired to send routes or
 * workers; legacy links remain authoritative until the full migration.
 */
final class MultiIdentitySenderAccess
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<array<string,mixed>> */
    public function assignedNumbers(int $userId, bool $forSending = true): array
    {
        if ($userId < 1) {
            return [];
        }
        $statement = $this->pdo->prepare(
            "SELECT n.id, n.ns_number, n.ns_domain, n.owner_ns_user, n.label, n.active, i.id AS identity_id
             FROM users u
             JOIN provider_identity_memberships m ON m.user_id = u.id
             JOIN provider_identities i ON i.id = m.identity_id
             JOIN sms_numbers n ON n.ns_domain = i.ns_domain AND n.owner_ns_user = i.ns_user
             JOIN user_numbers un ON un.sms_number_id = n.id AND un.user_id = u.id
             WHERE u.id = :user_id AND u.status = 'active' "
             . ($forSending ? 'AND n.active = 1 ' : '') .
            'ORDER BY n.label COLLATE NOCASE, n.ns_number, n.id'
        );
        $statement->execute([':user_id' => $userId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
