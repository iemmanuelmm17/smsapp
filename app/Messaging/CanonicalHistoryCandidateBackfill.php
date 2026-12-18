<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Dormant, non-routed staging prototype. Candidate rows are NOT authoritative:
 * legacy records may change after staging. No command or route invokes this.
 */
final class CanonicalHistoryCandidateBackfill
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array{inserted:int,existing:int} */
    public function stage(): array
    {
        if ($this->pdo->inTransaction()) {
            throw new RuntimeException('Candidate staging requires its own transaction.');
        }
        if ((int) $this->pdo->query('PRAGMA foreign_keys')->fetchColumn() !== 1) {
            throw new RuntimeException('Foreign keys must be enabled.');
        }
        $this->pdo->beginTransaction();
        try {
            $inventory = (new CanonicalHistoryInventory($this->pdo))->inspect();
            if ($inventory['resolved'] !== $inventory['session_rows']) {
                throw new RuntimeException('Unresolved history prevents candidate staging.');
            }
            $sessions = $this->pdo->query(
                'SELECT s.owner_user_id, s.session_id, i.id AS identity_id
                 FROM sessions_cache s
                 JOIN user_ns_links l ON l.user_id = s.owner_user_id AND l.ns_domain = s.ns_domain
                 JOIN provider_identities i ON i.ns_user = l.ns_user AND i.ns_domain = l.ns_domain
                 ORDER BY s.id'
            );
            $resolver = new CanonicalHistoryResolver($this->pdo);
            $find = $this->pdo->prepare('SELECT legacy_owner_id, sms_number_id FROM canonical_history_candidates WHERE identity_id = :identity AND session_id = :session');
            $insert = $this->pdo->prepare('INSERT INTO canonical_history_candidates (identity_id, session_id, legacy_owner_id, sms_number_id, staged_at) VALUES (:identity, :session, :owner, :number, :staged)');
            $result = ['inserted' => 0, 'existing' => 0];
            while ($row = $sessions->fetch(PDO::FETCH_ASSOC)) {
                $identity = (int) $row['identity_id'];
                $session = (string) $row['session_id'];
                $resolved = $resolver->resolve($identity, $session);
                if ($resolved['status'] !== 'resolved' || $resolved['owner_user_id'] !== (int) $row['owner_user_id']) {
                    throw new RuntimeException('Conversation changed or is ambiguous.');
                }
                $find->execute([':identity' => $identity, ':session' => $session]);
                $candidate = $find->fetch(PDO::FETCH_ASSOC);
                if (is_array($candidate)) {
                    if ((int) $candidate['legacy_owner_id'] !== $resolved['owner_user_id'] || (int) $candidate['sms_number_id'] !== $resolved['sms_number_id']) {
                        throw new RuntimeException('Existing candidate conflicts with current history.');
                    }
                    $result['existing']++;
                    continue;
                }
                $insert->execute([':identity' => $identity, ':session' => $session, ':owner' => $resolved['owner_user_id'], ':number' => $resolved['sms_number_id'], ':staged' => gmdate('Y-m-d\TH:i:s\Z')]);
                $result['inserted']++;
            }
            $total = (int) $this->pdo->query('SELECT COUNT(*) FROM canonical_history_candidates')->fetchColumn();
            if ($total !== $inventory['session_rows']) {
                throw new RuntimeException('Unexpected or stale candidate rows prevent staging.');
            }
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
