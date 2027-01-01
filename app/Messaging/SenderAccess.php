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
             JOIN users u ON u.id = un.user_id AND u.status = \'active\'
             JOIN sms_numbers sn ON sn.id = un.sms_number_id
             JOIN user_ns_links l ON l.user_id = un.user_id
             WHERE un.user_id = :user_id ' . ($activeOnly ? 'AND sn.active = 1 ' : '') . '
               AND sn.ns_domain = l.ns_domain AND sn.owner_ns_user = l.ns_user
             ORDER BY sn.label COLLATE NOCASE, sn.ns_number'
        );
        $query->execute([':user_id' => $userId]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Resolve one exact sender for the existing legacy-link delivery paths.
     * This is a point-in-time check, not a lock across provider delivery.
     * @return array{ns_number:string,ns_domain:string,owner_ns_user:string,label:string}|null
     */
    public function senderForSending(int $userId, string $number): ?array
    {
        if ($userId < 1 || $number === '') return null;
        $query = $this->pdo->prepare(
            "SELECT sn.ns_number,sn.ns_domain,sn.owner_ns_user,sn.label
             FROM users u JOIN user_ns_links l ON l.user_id=u.id
             JOIN user_numbers un ON un.user_id=u.id
             JOIN sms_numbers sn ON sn.id=un.sms_number_id
             WHERE u.id=:user_id AND u.status='active' AND sn.active=1
               AND sn.ns_number=:number AND sn.ns_domain=l.ns_domain AND sn.owner_ns_user=l.ns_user LIMIT 1"
        );
        $query->execute([':user_id'=>$userId, ':number'=>$number]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Check a single assignment against the user's current provider identity.
     * Inactive numbers may be viewed but cannot be used to send.
     * This is a foundation for shared numbers; it does not enable sharing.
     */
    public function canAccessNumber(int $userId, string $number, bool $forSending = false): bool
    {
        if ($userId < 1 || preg_match('/^[0-9]{7,15}$/D', $number) !== 1) {
            return false;
        }
        $query = $this->pdo->prepare(
            "SELECT 1 FROM users u
             JOIN user_ns_links l ON l.user_id = u.id
             JOIN user_numbers un ON un.user_id = u.id
             JOIN sms_numbers sn ON sn.id = un.sms_number_id
             WHERE u.id = :user_id AND u.status = 'active'
               AND sn.ns_number = :number
               AND sn.owner_ns_user = l.ns_user AND sn.ns_domain = l.ns_domain "
             . ($forSending ? 'AND sn.active = 1 ' : '') . 'LIMIT 1'
        );
        $query->execute([':user_id' => $userId, ':number' => $number]);
        return $query->fetchColumn() !== false;
    }

}
