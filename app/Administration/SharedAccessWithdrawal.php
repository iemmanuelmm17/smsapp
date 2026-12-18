<?php
declare(strict_types=1);

namespace SmsApp\Administration;

use PDO;
use RuntimeException;
use SmsApp\Support\HttpException;
use Throwable;

/**
 * Fixture-only atomic composition of assignment and optional membership
 * revocation. No live routes, queued sends or notifications are affected.
 * Not caller authentication or a complete account-removal workflow.
 */
final class SharedAccessWithdrawal
{
    public function __construct(private readonly PDO $pdo) {}

    /**
     * @param list<int> $numberIds At most 100 entries; repeated IDs are deduplicated.
     * @return array{assignments_removed:int,membership_removed:bool}
     */
    public function revoke(int $actorId, int $userId, int $identityId, array $numberIds, bool $removeMembership, string $ipAddress = '', string $userAgent = ''): array
    {
        if ($actorId < 1 || $userId < 1 || $identityId < 1 || !array_is_list($numberIds) || count($numberIds) > 100 || ($numberIds === [] && !$removeMembership)) {
            throw new HttpException(422, 'invalid_shared_withdrawal', 'Choose an identity and a valid withdrawal.');
        }
        $unique = [];
        foreach ($numberIds as $numberId) {
            if (!is_int($numberId) || $numberId < 1) {
                throw new HttpException(422, 'invalid_shared_withdrawal', 'Choose valid sender numbers.');
            }
            $unique[$numberId] = true;
        }
        $owns = !$this->pdo->inTransaction();
        $savepoint = null;
        if ($owns) $this->pdo->beginTransaction();
        else {
            $savepoint = 'shared_withdraw_' . bin2hex(random_bytes(8));
            $this->pdo->exec('SAVEPOINT ' . $savepoint);
        }
        try {
            $admin = $this->pdo->prepare("SELECT 1 FROM users WHERE id=:id AND role='super_admin' AND status='active' LIMIT 1");
            $admin->execute([':id'=>$actorId]);
            if ($admin->fetchColumn() === false) {
                throw new HttpException(403, 'membership_admin_required', 'A current super administrator is required.');
            }
            if ((int) $this->pdo->query('PRAGMA foreign_keys')->fetchColumn() !== 1) {
                throw new RuntimeException('Withdrawal requires SQLite foreign keys.');
            }
            // Refuse a wrong identity, even if the account has several memberships.
            // Inactive numbers are intentionally removable.
            $match = $this->pdo->prepare('SELECT 1 FROM provider_identities i JOIN sms_numbers n
                ON n.owner_ns_user=i.ns_user AND n.ns_domain=i.ns_domain
                WHERE i.id=:identity AND n.id=:number LIMIT 1');
            foreach (array_keys($unique) as $numberId) {
                $match->execute([':identity'=>$identityId, ':number'=>$numberId]);
                if ($match->fetchColumn() === false) {
                    throw new HttpException(409, 'withdrawal_identity_mismatch', 'Each number must belong to the chosen identity.');
                }
            }
            $assignment = new SharedNumberRevocation($this->pdo);
            $removed = 0;
            foreach (array_keys($unique) as $numberId) {
                if ($assignment->revoke($actorId, $userId, $numberId, $ipAddress, $userAgent)) $removed++;
            }
            // The existing primitive refuses legacy-linked identities, unresolved
            // orphans and remaining assignments. A refusal rolls back all removals.
            $membershipRemoved = $removeMembership && (new SharedIdentityMembershipRevocation($this->pdo))
                ->revoke($actorId, $userId, $identityId, $ipAddress, $userAgent);
            if ($owns) $this->pdo->commit();
            else $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            return ['assignments_removed'=>$removed, 'membership_removed'=>$membershipRemoved];
        } catch (Throwable $exception) {
            if ($owns) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            } else {
                try {
                    $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                    $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
                } catch (Throwable $rollbackError) {
                    throw new RuntimeException('Withdrawal savepoint rollback failed; discard the caller transaction.', 0, $exception);
                }
            }
            throw $exception;
        }
    }
}
