<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use RuntimeException;

/** Aggregate, read-only inventory of legacy history; not an authorization gate. */
final class CanonicalHistoryInventory
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array<string,int> Conversation counts are session rows, not distinct provider sessions. */
    public function inspect(): array
    {
        $result = array_fill_keys([
            'session_rows', 'resolved', 'missing_owner_link', 'domain_mismatch', 'missing_identity',
            'missing_membership', 'duplicate_owners', 'invalid_number', 'number_not_found',
            'ambiguous_number', 'invalid', 'not_found', 'message_rows', 'locally_deleted_sessions',
            'local_read_overrides', 'folder_assignments',
        ], 0);
        $resolver = new CanonicalHistoryResolver($this->pdo);
        $sessions = $this->pdo->query(
            'SELECT s.session_id, s.ns_domain AS session_domain, l.ns_domain AS link_domain, i.id AS identity_id,
                    l.user_id AS linked_user
             FROM sessions_cache s
             LEFT JOIN user_ns_links l ON l.user_id = s.owner_user_id
             LEFT JOIN provider_identities i ON i.ns_user = l.ns_user AND i.ns_domain = l.ns_domain
             ORDER BY s.id'
        );
        while ($row = $sessions->fetch(PDO::FETCH_ASSOC)) {
            $result['session_rows']++;
            if ($row['linked_user'] === null) {
                $status = 'missing_owner_link';
            } elseif ($row['session_domain'] !== $row['link_domain']) {
                $status = 'domain_mismatch';
            } elseif ($row['identity_id'] === null) {
                $status = 'missing_identity';
            } else {
                $status = $resolver->resolve((int) $row['identity_id'], (string) $row['session_id'])['status'];
            }
            if (!array_key_exists($status, $result)) {
                throw new RuntimeException('Unexpected canonical history status.');
            }
            $result[$status]++;
        }
        foreach ([
            'message_rows' => 'SELECT COUNT(*) FROM messages',
            'locally_deleted_sessions' => 'SELECT COUNT(*) FROM sessions_cache WHERE local_deleted_at IS NOT NULL',
            'local_read_overrides' => 'SELECT COUNT(*) FROM sessions_cache WHERE local_read_status IS NOT NULL',
            'folder_assignments' => 'SELECT COUNT(*) FROM session_folder',
        ] as $name => $sql) {
            $result[$name] = (int) $this->pdo->query($sql)->fetchColumn();
        }
        return $result;
    }
}
