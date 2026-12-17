<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;

/** Centralizes the existing local-user and provider-identity sender access rule. */
final class SenderAccess
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<array<string,mixed>> */
    public function assignedNumbers(int $userId, bool $activeOnly = true): array
    {
        $query = $this->pdo->prepare(
            'SELECT ' . ($activeOnly ? 'sn.ns_number, sn.ns_domain, sn.owner_ns_user, sn.label' : 'sn.ns_number, sn.label, sn.active') . '
             FROM user_numbers un
             JOIN sms_numbers sn ON sn.id = un.sms_number_id
             JOIN user_ns_links l ON l.user_id = un.user_id
             WHERE un.user_id = :user_id ' . ($activeOnly ? 'AND sn.active = 1 ' : '') . '
               AND sn.ns_domain = l.ns_domain AND sn.owner_ns_user = l.ns_user
             ORDER BY sn.label COLLATE NOCASE, sn.ns_number'
        );
        $query->execute([':user_id' => $userId]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }
}
