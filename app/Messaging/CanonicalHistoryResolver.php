<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use SmsApp\Support\HttpException;

/**
 * Read-only, non-routed inventory of legacy conversation ownership.
 * It neither authorizes an actor nor migrates or merges any data.
 */
final class CanonicalHistoryResolver
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array{status:string,owner_user_id?:int,sms_number_id?:int} */
    public function resolve(int $identityId, string $sessionId): array
    {
        if ($identityId < 1 || $sessionId === '' || strlen($sessionId) > 255) {
            return ['status' => 'invalid'];
        }
        $query = $this->pdo->prepare(
            'SELECT s.owner_user_id, s.smsani, i.ns_user, i.ns_domain,
                EXISTS (SELECT 1 FROM provider_identity_memberships m WHERE m.user_id = l.user_id AND m.identity_id = i.id) AS has_membership
             FROM provider_identities i
             JOIN user_ns_links l ON l.ns_user = i.ns_user AND l.ns_domain = i.ns_domain
             JOIN sessions_cache s ON s.owner_user_id = l.user_id AND s.ns_domain = i.ns_domain
             WHERE i.id = :identity_id AND s.session_id = :session_id'
        );
        $query->execute([':identity_id' => $identityId, ':session_id' => $sessionId]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) === 0) {
            return ['status' => 'not_found'];
        }
        if (count($rows) !== 1) {
            return ['status' => 'duplicate_owners'];
        }
        $row = $rows[0];
        if (!(int) $row['has_membership']) {
            return ['status' => 'missing_membership'];
        }
        $key = self::numberKey((string) $row['smsani']);
        if ($key === null) {
            return ['status' => 'invalid_number'];
        }
        $numbers = $this->pdo->prepare('SELECT id, ns_number FROM sms_numbers WHERE owner_ns_user = :user AND ns_domain = :domain');
        $numbers->execute([':user' => $row['ns_user'], ':domain' => $row['ns_domain']]);
        $matches = [];
        while ($number = $numbers->fetch(PDO::FETCH_ASSOC)) {
            if (self::numberKey((string) $number['ns_number']) === $key) {
                $matches[] = (int) $number['id'];
            }
        }
        if (count($matches) !== 1) {
            return ['status' => count($matches) === 0 ? 'number_not_found' : 'ambiguous_number'];
        }
        return ['status' => 'resolved', 'owner_user_id' => (int) $row['owner_user_id'], 'sms_number_id' => $matches[0]];
    }

    private static function numberKey(string $value): ?string
    {
        try {
            $number = PhoneNumber::normalize($value);
        } catch (HttpException) {
            return null;
        }
        return strlen($number) === 11 && str_starts_with($number, '1') ? substr($number, 1) : $number;
    }
}
