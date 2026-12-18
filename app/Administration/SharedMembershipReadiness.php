<?php
declare(strict_types=1);

namespace SmsApp\Administration;

use PDO;

/** Aggregate read-only diagnostics; not a grant/revoke plan or authorization. */
final class SharedMembershipReadiness
{
    public function __construct(private readonly PDO $pdo) {}

    /** @return array<string,int> Counts may overlap. Caller supplies a read transaction. */
    public function inspect(): array
    {
        $queries = [
            'legacy_links' => 'SELECT COUNT(*) FROM user_ns_links',
            'memberships' => 'SELECT COUNT(*) FROM provider_identity_memberships',
            'legacy_links_missing_exact_membership' => "SELECT COUNT(*) FROM user_ns_links l
                WHERE NOT EXISTS (SELECT 1 FROM provider_identity_memberships m JOIN provider_identities i ON i.id=m.identity_id
                    WHERE m.user_id=l.user_id AND i.ns_user=l.ns_user AND i.ns_domain=l.ns_domain)",
            'memberships_missing_user_or_identity' => 'SELECT COUNT(*) FROM provider_identity_memberships m
                LEFT JOIN users u ON u.id=m.user_id LEFT JOIN provider_identities i ON i.id=m.identity_id
                WHERE u.id IS NULL OR i.id IS NULL',
            'memberships_for_disabled_users' => "SELECT COUNT(*) FROM provider_identity_memberships m JOIN users u ON u.id=m.user_id WHERE u.status<>'active'",
            'secondary_memberships' => "SELECT COUNT(*) FROM provider_identity_memberships m JOIN users u ON u.id=m.user_id
                JOIN provider_identities i ON i.id=m.identity_id
                WHERE NOT EXISTS (SELECT 1 FROM user_ns_links l WHERE l.user_id=m.user_id AND l.ns_user=i.ns_user AND l.ns_domain=i.ns_domain)",
            'secondary_with_identity_assignments' => "SELECT COUNT(*) FROM provider_identity_memberships m JOIN users u ON u.id=m.user_id
                JOIN provider_identities i ON i.id=m.identity_id
                WHERE NOT EXISTS (SELECT 1 FROM user_ns_links l WHERE l.user_id=m.user_id AND l.ns_user=i.ns_user AND l.ns_domain=i.ns_domain)
                  AND EXISTS (SELECT 1 FROM user_numbers un JOIN sms_numbers n ON n.id=un.sms_number_id
                      WHERE un.user_id=m.user_id AND n.owner_ns_user=i.ns_user AND n.ns_domain=i.ns_domain)",
            'secondary_with_orphan_assignments' => "SELECT COUNT(*) FROM provider_identity_memberships m JOIN users u ON u.id=m.user_id
                JOIN provider_identities i ON i.id=m.identity_id
                WHERE NOT EXISTS (SELECT 1 FROM user_ns_links l WHERE l.user_id=m.user_id AND l.ns_user=i.ns_user AND l.ns_domain=i.ns_domain)
                  AND EXISTS (SELECT 1 FROM user_numbers un LEFT JOIN sms_numbers n ON n.id=un.sms_number_id
                      WHERE un.user_id=m.user_id AND n.id IS NULL)",
            'secondary_without_assignment_blockers' => "SELECT COUNT(*) FROM provider_identity_memberships m JOIN users u ON u.id=m.user_id
                JOIN provider_identities i ON i.id=m.identity_id
                WHERE NOT EXISTS (SELECT 1 FROM user_ns_links l WHERE l.user_id=m.user_id AND l.ns_user=i.ns_user AND l.ns_domain=i.ns_domain)
                  AND NOT EXISTS (SELECT 1 FROM user_numbers un LEFT JOIN sms_numbers n ON n.id=un.sms_number_id
                      WHERE un.user_id=m.user_id AND (n.id IS NULL OR (n.owner_ns_user=i.ns_user AND n.ns_domain=i.ns_domain)))",
            'assignments' => 'SELECT COUNT(*) FROM user_numbers',
            'assignments_missing_user_or_number' => 'SELECT COUNT(*) FROM user_numbers un
                LEFT JOIN users u ON u.id=un.user_id LEFT JOIN sms_numbers n ON n.id=un.sms_number_id WHERE u.id IS NULL OR n.id IS NULL',
            'assignments_without_exact_membership' => "SELECT COUNT(*) FROM user_numbers un JOIN users u ON u.id=un.user_id
                JOIN sms_numbers n ON n.id=un.sms_number_id
                WHERE NOT EXISTS (SELECT 1 FROM provider_identity_memberships m JOIN provider_identities i ON i.id=m.identity_id
                    WHERE m.user_id=un.user_id AND i.ns_user=n.owner_ns_user AND i.ns_domain=n.ns_domain)",
        ];
        $result = [];
        foreach ($queries as $key => $sql) $result[$key] = (int) $this->pdo->query($sql)->fetchColumn();
        return $result;
    }
}
