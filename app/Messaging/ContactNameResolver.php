<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;

/** Resolves a phone number only against contacts visible to this owner. */
final class ContactNameResolver
{
    public function __construct(private readonly PDO $pdo) {}

    public function nameForNumber(int $ownerId, string $number): string
    {
        $key = self::numberKey($number);
        if ($ownerId < 1 || $key === '') {
            return '';
        }
        $query = $this->pdo->prepare(
            "SELECT DISTINCT c.full_name, c.phone_numbers FROM contacts_cache c
             LEFT JOIN contact_shares cs ON cs.contact_id = c.id AND cs.shared_with_user_id = :viewer
             LEFT JOIN user_ns_links l ON l.user_id = :linked_user
             WHERE (c.owner_user_id = :app_owner AND c.scope = 'app_shared')
                OR (c.owner_user_id = :personal_owner AND c.scope = 'personal' AND l.ns_domain <> '' AND c.ns_domain = l.ns_domain)
                OR (c.scope = 'shared' AND l.ns_domain <> '' AND c.ns_domain = l.ns_domain)
                OR (cs.id IS NOT NULL AND l.ns_domain <> '' AND c.ns_domain = l.ns_domain
                    AND EXISTS (SELECT 1 FROM user_ns_links owner_link WHERE owner_link.user_id = c.owner_user_id AND owner_link.ns_domain = c.ns_domain))"
        );
        $query->execute([':viewer' => $ownerId, ':linked_user' => $ownerId, ':app_owner' => $ownerId, ':personal_owner' => $ownerId]);
        $names = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $numbers = json_decode((string) ($row['phone_numbers'] ?? ''), true);
            if (!is_array($numbers)) continue;
            foreach ($numbers as $candidate) {
                if (is_scalar($candidate) && self::numberKey((string) $candidate) === $key) {
                    $name = trim((string) ($row['full_name'] ?? ''));
                    if ($name !== '') $names[$name] = true;
                    break;
                }
            }
        }
        return count($names) === 1 ? (string) array_key_first($names) : '';
    }

    private static function numberKey(string $number): string
    {
        $number = trim($number);
        if ($number === '' || preg_match('/[^0-9+().\s-]/', $number)) return '';
        $digits = preg_replace('/\D+/', '', $number) ?? '';
        if (strlen($digits) === 11 && str_starts_with($digits, '1')) $digits = substr($digits, 1);
        return strlen($digits) >= 7 && strlen($digits) <= 15 ? $digits : '';
    }
}
