<?php
declare(strict_types=1);

namespace SmsApp\Administration;

use PDO;
use RuntimeException;
use SmsApp\Support\HttpException;
use Throwable;

/**
 * Fixture-only atomic composition of existing membership and assignment grants.
 * Not routed, not caller authentication, not provider authority verification,
 * and not permission to enable or use the owner-scoped production inbox.
 */
final class SharedAccessProvisioning
{
    public function __construct(private readonly PDO $pdo) {}

    /**
     * @param list<int> $numberIds One to 100 entries; repeated IDs are deduplicated.
     * @return array{membership_created:bool,assignments_created:int}
     */
    public function grant(int $actorId, int $userId, int $identityId, array $numberIds, string $ipAddress = '', string $userAgent = ''): array
    {
        if ($actorId < 1 || $userId < 1 || $identityId < 1 || !array_is_list($numberIds) || $numberIds === [] || count($numberIds) > 100) {
            throw new HttpException(422, 'invalid_shared_provisioning', 'Choose an identity and between 1 and 100 numbers.');
        }
        $unique = [];
        foreach ($numberIds as $numberId) {
            if (!is_int($numberId) || $numberId < 1) {
                throw new HttpException(422, 'invalid_shared_provisioning', 'Choose valid sender numbers.');
            }
            $unique[$numberId] = true;
        }
        $owns = !$this->pdo->inTransaction();
        $savepoint = null;
        if ($owns) $this->pdo->beginTransaction();
        else {
            $savepoint = 'shared_provision_' . bin2hex(random_bytes(8));
            $this->pdo->exec('SAVEPOINT ' . $savepoint);
        }
        try {
            $admin = $this->pdo->prepare("SELECT 1 FROM users WHERE id=:id AND role='super_admin' AND status='active' LIMIT 1");
            $admin->execute([':id'=>$actorId]);
            if ($admin->fetchColumn() === false) {
                throw new HttpException(403, 'membership_admin_required', 'A current super administrator is required.');
            }
            if ((int) $this->pdo->query('PRAGMA foreign_keys')->fetchColumn() !== 1) {
                throw new RuntimeException('Provisioning requires SQLite foreign keys.');
            }
            // Ensure every selected number belongs to the requested identity,
            // even when the target is already a member of several identities.
            $match = $this->pdo->prepare('SELECT 1 FROM provider_identities i JOIN sms_numbers n
                ON n.owner_ns_user=i.ns_user AND n.ns_domain=i.ns_domain
                WHERE i.id=:identity AND n.id=:number LIMIT 1');
            foreach (array_keys($unique) as $numberId) {
                $match->execute([':identity'=>$identityId, ':number'=>$numberId]);
                if ($match->fetchColumn() === false) {
                    throw new HttpException(409, 'provisioning_identity_mismatch', 'Each number must belong to the chosen identity.');
                }
            }
            $membership = (new SharedIdentityMembershipGrant($this->pdo))->grant($actorId, $userId, $identityId, $ipAddress, $userAgent);
            $assignment = new SharedNumberGrant($this->pdo);
            $created = 0;
            foreach (array_keys($unique) as $numberId) {
                if ($assignment->grant($actorId, $userId, $numberId, $ipAddress, $userAgent)) $created++;
            }
            if ($owns) $this->pdo->commit();
            else $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            return ['membership_created'=>$membership, 'assignments_created'=>$created];
        } catch (Throwable $exception) {
            if ($owns) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            } else {
                try {
                    $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                    $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
                } catch (Throwable $rollbackError) {
                    throw new RuntimeException('Provisioning savepoint rollback failed; discard the caller transaction.', 0, $exception);
                }
            }
            throw $exception;
        }
    }
}
