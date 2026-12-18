<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use SmsApp\Support\HttpException;

/**
 * Fail-closed shared-conversation authorization foundation. Not yet connected
 * to Inbox routes; every message, media, export and action path must use the
 * same authorization before shared identities may be enabled.
 */
final class SharedConversationAccess
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array{owner_user_id:int, sms_number_id:int}|null */
    public function resolve(int $actorId, int $ownerId, string $sessionId): ?array
    {
        if ($actorId < 1 || $ownerId < 1 || $sessionId === '' || strlen($sessionId) > 255) {
            return null;
        }
        $query = $this->pdo->prepare(
            "SELECT s.smsani, n.id AS number_id, n.ns_number, un.user_id AS assigned_user_id
             FROM sessions_cache s
             JOIN user_ns_links owner_link ON owner_link.user_id = s.owner_user_id
             JOIN provider_identity_memberships owner_membership ON owner_membership.user_id = s.owner_user_id
             JOIN provider_identities i ON i.id = owner_membership.identity_id
             JOIN provider_identity_memberships actor_membership ON actor_membership.identity_id = i.id
             JOIN users actor ON actor.id = actor_membership.user_id AND actor.status = 'active'
             JOIN sms_numbers n ON n.owner_ns_user = i.ns_user AND n.ns_domain = i.ns_domain
             LEFT JOIN user_numbers un ON un.user_id = actor.id AND un.sms_number_id = n.id
             WHERE s.owner_user_id = :owner_id AND s.session_id = :session_id AND actor.id = :actor_id
               AND owner_link.ns_user = i.ns_user AND owner_link.ns_domain = i.ns_domain
               AND s.ns_domain = i.ns_domain AND n.owner_ns_user = i.ns_user AND n.ns_domain = i.ns_domain
               AND NOT EXISTS (SELECT 1 FROM sessions_cache duplicate
                   JOIN user_ns_links dl ON dl.user_id = duplicate.owner_user_id
                   WHERE duplicate.owner_user_id <> s.owner_user_id AND duplicate.session_id = s.session_id
                     AND duplicate.ns_domain = i.ns_domain AND dl.ns_user = i.ns_user AND dl.ns_domain = i.ns_domain)"
        );
        $query->execute([':owner_id' => $ownerId, ':session_id' => $sessionId, ':actor_id' => $actorId]);
        $numberId = null;
        $isAssigned = false;
        while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
            $sessionNumber = $this->numberKey((string) $row['smsani']);
            $assignedNumber = $this->numberKey((string) $row['ns_number']);
            if ($sessionNumber === null || $assignedNumber === null || $sessionNumber !== $assignedNumber) {
                continue;
            }
            if ($numberId !== null) {
                return null; // Two identity numbers normalize to the same endpoint.
            }
            $numberId = (int) $row['number_id'];
            $isAssigned = $row['assigned_user_id'] !== null;
        }
        return $numberId === null || !$isAssigned ? null : ['owner_user_id' => $ownerId, 'sms_number_id' => $numberId];
    }

    private function numberKey(string $value): ?string
    {
        try {
            $number = PhoneNumber::normalize($value);
        } catch (HttpException) {
            return null;
        }
        // Only the explicitly supported NANP 10/11 digit equivalent is folded.
        return strlen($number) === 11 && str_starts_with($number, '1') ? substr($number, 1) : $number;
    }
}
