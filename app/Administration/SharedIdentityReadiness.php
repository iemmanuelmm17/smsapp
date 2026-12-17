<?php
declare(strict_types=1);

namespace SmsApp\Administration;

use PDO;

/** Read-only consistency checks for the dormant shared-identity foundation. */
final class SharedIdentityReadiness
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array<string,int> Aggregate counts only; no account or number details. */
    public function inspect(): array
    {
        $queries = [
            'legacy_links' => 'SELECT COUNT(*) FROM user_ns_links',
            'memberships' => 'SELECT COUNT(*) FROM provider_identity_memberships',
            'missing_memberships' => 'SELECT COUNT(*) FROM user_ns_links l LEFT JOIN provider_identity_memberships m ON m.user_id = l.user_id WHERE m.user_id IS NULL',
            'extra_memberships' => 'SELECT COUNT(*) FROM provider_identity_memberships m LEFT JOIN user_ns_links l ON l.user_id = m.user_id WHERE l.user_id IS NULL',
            'mismatched_memberships' => 'SELECT COUNT(*) FROM user_ns_links l JOIN provider_identity_memberships m ON m.user_id = l.user_id LEFT JOIN provider_identities i ON i.id = m.identity_id WHERE i.id IS NULL OR i.ns_user <> l.ns_user OR i.ns_domain <> l.ns_domain',
            'assignments' => 'SELECT COUNT(*) FROM user_numbers',
            'assignments_without_matching_identity' => 'SELECT COUNT(*) FROM user_numbers un LEFT JOIN user_ns_links l ON l.user_id = un.user_id LEFT JOIN sms_numbers n ON n.id = un.sms_number_id WHERE l.user_id IS NULL OR n.id IS NULL OR l.ns_user <> n.owner_ns_user OR l.ns_domain <> n.ns_domain',
        ];
        $result = [];
        foreach ($queries as $name => $sql) {
            $result[$name] = (int) $this->pdo->query($sql)->fetchColumn();
        }
        return $result;
    }
}
