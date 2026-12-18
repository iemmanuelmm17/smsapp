<?php
declare(strict_types=1);

namespace SmsApp\Administration;

use PDO;
use RuntimeException;
use SmsApp\Database\AuditLog;
use SmsApp\Support\HttpException;
use Throwable;

/**
 * Fixture-only, non-routed identity membership experiment. It does not prove
 * provider authority, authenticate the caller or enable shared access.
 * Do not use on production data.
 */
final class SharedIdentityMembershipGrant
{
    public function __construct(private readonly PDO $pdo) {}

    /** Return true if inserted; an existing eligible membership is a no-op. */
    public function grant(int $actorId, int $userId, int $identityId, string $ipAddress = '', string $userAgent = ''): bool
    {
        if ($actorId < 1 || $userId < 1 || $identityId < 1) {
            throw new HttpException(422, 'invalid_membership', 'Choose a valid account and provider identity.');
        }
        $owns = !$this->pdo->inTransaction();
        $savepoint = null;
        if ($owns) {
            $this->pdo->beginTransaction();
        } else {
            $savepoint = 'membership_grant_' . bin2hex(random_bytes(8));
            $this->pdo->exec('SAVEPOINT ' . $savepoint);
        }
        try {
            $admin = $this->pdo->prepare("SELECT 1 FROM users WHERE id=:id AND role='super_admin' AND status='active' LIMIT 1");
            $admin->execute([':id'=>$actorId]);
            if ($admin->fetchColumn() === false) {
                throw new HttpException(403, 'membership_admin_required', 'A current super administrator is required.');
            }
            $target = $this->pdo->prepare(
                "SELECT i.ns_user,i.ns_domain FROM provider_identities i JOIN users u ON u.id=:user_id AND u.status='active'
                 WHERE i.id=:identity_id LIMIT 1"
            );
            $target->execute([':user_id'=>$userId, ':identity_id'=>$identityId]);
            $identity = $target->fetch(PDO::FETCH_ASSOC);
            if (!is_array($identity)) {
                throw new HttpException(409, 'membership_not_eligible', 'The account and provider identity are not eligible.');
            }
            $existing = $this->pdo->prepare('SELECT 1 FROM provider_identity_memberships WHERE user_id=:user_id AND identity_id=:identity_id LIMIT 1');
            $existing->execute([':user_id'=>$userId, ':identity_id'=>$identityId]);
            $created = false;
            if ($existing->fetchColumn() === false) {
                if ((int) $this->pdo->query('PRAGMA foreign_keys')->fetchColumn() !== 1) {
                    throw new RuntimeException('Membership changes require SQLite foreign keys.');
                }
                $orphan = $this->pdo->prepare(
                    'SELECT 1 FROM user_numbers un LEFT JOIN sms_numbers n ON n.id=un.sms_number_id
                     WHERE un.user_id=:user_id AND n.id IS NULL LIMIT 1'
                );
                $orphan->execute([':user_id'=>$userId]);
                if ($orphan->fetchColumn() !== false) {
                    throw new HttpException(409, 'membership_unresolved_assignments', 'Existing number assignments need review before membership can change.');
                }
                // Do not turn stale or previously transferred assignments into
                // access merely by adding a membership, even for inactive numbers.
                $stale = $this->pdo->prepare(
                    'SELECT 1 FROM user_numbers un JOIN sms_numbers n ON n.id=un.sms_number_id
                     WHERE un.user_id=:user_id AND n.owner_ns_user=:ns_user AND n.ns_domain=:ns_domain LIMIT 1'
                );
                $stale->execute([':user_id'=>$userId, ':ns_user'=>$identity['ns_user'], ':ns_domain'=>$identity['ns_domain']]);
                if ($stale->fetchColumn() !== false) {
                    throw new HttpException(409, 'membership_stale_assignments', 'Existing number assignments need review before membership can be added.');
                }
                $now = gmdate('Y-m-d\TH:i:s\Z');
                $insert = $this->pdo->prepare(
                    'INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at)
                     VALUES (:user_id,:identity_id,:created_at,:updated_at)'
                );
                $insert->execute([':user_id'=>$userId, ':identity_id'=>$identityId, ':created_at'=>$now, ':updated_at'=>$now]);
                (new AuditLog($this->pdo))->record($actorId, 'provider_identity.membership_granted', 'identity_membership',
                    $userId . ':' . $identityId, 'membership', $ipAddress, $userAgent);
                $created = true;
            }
            if ($owns) {
                $this->pdo->commit();
            } else {
                $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            return $created;
        } catch (Throwable $exception) {
            if ($owns) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            } else {
                try {
                    $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                    $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
                } catch (Throwable $rollbackError) {
                    throw new RuntimeException('Membership savepoint rollback failed; discard the caller transaction.', 0, $exception);
                }
            }
            throw $exception;
        }
    }
}
