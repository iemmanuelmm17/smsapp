<?php
declare(strict_types=1);

namespace SmsApp\Administration;

use PDO;
use Throwable;

/** Read-only view of stored preparation data; never an authorization decision. */
final class SharedAccessDirectory
{
    private const LIMIT = 200;

    public function __construct(private readonly PDO $pdo) {}

    /**
     * The first 200 rows of each list, ordered by stable numeric IDs. Explicitly
     * indicate truncation; neither list is a complete integrity or access audit.
     * @return array{memberships:list<array<string,mixed>>,memberships_truncated:bool,assignments:list<array<string,mixed>>,assignments_truncated:bool}
     */
    public function inspect(): array
    {
        $owns = !$this->pdo->inTransaction();
        if ($owns) $this->pdo->beginTransaction();
        try {
            $memberships = $this->pdo->query(
                "SELECT m.user_id,m.identity_id,u.username,u.status AS user_status,i.ns_user,i.ns_domain,
                    CASE WHEN l.user_id IS NOT NULL THEN 1 ELSE 0 END AS legacy_linked
                 FROM provider_identity_memberships m
                 LEFT JOIN users u ON u.id=m.user_id
                 LEFT JOIN provider_identities i ON i.id=m.identity_id
                 LEFT JOIN user_ns_links l ON l.user_id=m.user_id AND l.ns_user=i.ns_user AND l.ns_domain=i.ns_domain
                 ORDER BY m.user_id,m.identity_id LIMIT " . (self::LIMIT + 1)
            )->fetchAll(PDO::FETCH_ASSOC);
            $assignments = $this->pdo->query(
                "SELECT un.user_id,un.sms_number_id,u.username,u.status AS user_status,
                    n.ns_number,n.label,n.active,n.owner_ns_user,n.ns_domain,
                    CASE WHEN m.user_id IS NOT NULL THEN 1 ELSE 0 END AS membership_found
                 FROM user_numbers un
                 LEFT JOIN users u ON u.id=un.user_id
                 LEFT JOIN sms_numbers n ON n.id=un.sms_number_id
                 LEFT JOIN provider_identities i ON i.ns_user=n.owner_ns_user AND i.ns_domain=n.ns_domain
                 LEFT JOIN provider_identity_memberships m ON m.identity_id=i.id AND m.user_id=un.user_id
                 ORDER BY un.user_id,un.sms_number_id LIMIT " . (self::LIMIT + 1)
            )->fetchAll(PDO::FETCH_ASSOC);
            $membershipsTruncated = count($memberships) > self::LIMIT;
            $assignmentsTruncated = count($assignments) > self::LIMIT;
            if ($membershipsTruncated) array_pop($memberships);
            if ($assignmentsTruncated) array_pop($assignments);
            if ($owns) $this->pdo->commit();
            return ['memberships'=>$memberships, 'memberships_truncated'=>$membershipsTruncated,
                'assignments'=>$assignments, 'assignments_truncated'=>$assignmentsTruncated];
        } catch (Throwable $exception) {
            if ($owns && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }
}
