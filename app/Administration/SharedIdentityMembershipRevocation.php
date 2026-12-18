<?php
declare(strict_types=1);

namespace SmsApp\Administration;

use PDO;
use RuntimeException;
use SmsApp\Database\AuditLog;
use SmsApp\Support\HttpException;
use Throwable;

/**
 * Fixture-only, non-routed membership revocation experiment. It does not
 * authenticate callers, unlink legacy accounts, cancel work or secure the
 * owner-scoped inbox. Do not use on production data.
 */
final class SharedIdentityMembershipRevocation
{
    public function __construct(private readonly PDO $pdo) {}

    /** Return true if removed; an absent membership is a no-op. */
    public function revoke(int $actorId, int $userId, int $identityId, string $ipAddress = '', string $userAgent = ''): bool
    {
        if ($actorId < 1 || $userId < 1 || $identityId < 1) {
            throw new HttpException(422, 'invalid_membership', 'Choose a valid account and provider identity.');
        }
        $owns = !$this->pdo->inTransaction();
        $savepoint = null;
        if ($owns) {
            $this->pdo->beginTransaction();
        } else {
            $savepoint = 'membership_revoke_' . bin2hex(random_bytes(8));
            $this->pdo->exec('SAVEPOINT ' . $savepoint);
        }
        try {
            $admin = $this->pdo->prepare("SELECT 1 FROM users WHERE id=:id AND role='super_admin' AND status='active' LIMIT 1");
            $admin->execute([':id'=>$actorId]);
            if ($admin->fetchColumn() === false) {
                throw new HttpException(403, 'membership_admin_required', 'A current super administrator is required.');
            }
            $query = $this->pdo->prepare(
                'SELECT i.ns_user,i.ns_domain FROM provider_identity_memberships m
                 JOIN provider_identities i ON i.id=m.identity_id
                 WHERE m.user_id=:user_id AND m.identity_id=:identity_id LIMIT 1'
            );
            $query->execute([':user_id'=>$userId, ':identity_id'=>$identityId]);
            $identity = $query->fetch(PDO::FETCH_ASSOC);
            $removed = false;
            if (is_array($identity)) {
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
                // Do not desynchronize an authoritative legacy link.
                $legacy = $this->pdo->prepare(
                    'SELECT 1 FROM user_ns_links WHERE user_id=:user_id AND ns_user=:ns_user AND ns_domain=:ns_domain LIMIT 1'
                );
                $legacy->execute([':user_id'=>$userId, ':ns_user'=>$identity['ns_user'], ':ns_domain'=>$identity['ns_domain']]);
                if ($legacy->fetchColumn() !== false) {
                    throw new HttpException(409, 'membership_legacy_linked', 'The legacy-linked identity requires a coordinated unlink workflow.');
                }
                // Deleting the membership alone could leave assignments that
                // silently regain access if membership is later restored.
                $assignments = $this->pdo->prepare(
                    'SELECT 1 FROM user_numbers un JOIN sms_numbers n ON n.id=un.sms_number_id
                     WHERE un.user_id=:user_id AND n.owner_ns_user=:ns_user AND n.ns_domain=:ns_domain LIMIT 1'
                );
                $assignments->execute([':user_id'=>$userId, ':ns_user'=>$identity['ns_user'], ':ns_domain'=>$identity['ns_domain']]);
                if ($assignments->fetchColumn() !== false) {
                    throw new HttpException(409, 'membership_assignments_remain', 'Remove and audit this identity’s number assignments first.');
                }
                $delete = $this->pdo->prepare('DELETE FROM provider_identity_memberships WHERE user_id=:user_id AND identity_id=:identity_id');
                $delete->execute([':user_id'=>$userId, ':identity_id'=>$identityId]);
                $removed = $delete->rowCount() === 1;
                if ($removed) {
                    (new AuditLog($this->pdo))->record($actorId, 'provider_identity.membership_revoked', 'identity_membership',
                        $userId . ':' . $identityId, 'membership', $ipAddress, $userAgent);
                }
            }
            if ($owns) {
                $this->pdo->commit();
            } else {
                $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            return $removed;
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
