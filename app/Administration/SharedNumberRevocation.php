<?php
declare(strict_types=1);

namespace SmsApp\Administration;

use PDO;
use RuntimeException;
use SmsApp\Database\AuditLog;
use SmsApp\Support\HttpException;
use Throwable;

/**
 * Non-routed, fixture-tested administrative primitive. It removes a single
 * assignment and writes an audit record atomically. It does not secure legacy
 * routes, cancel queued work, enforce a minimum assignment policy, transfer
 * numbers, or enable shared inbox access.
 */
final class SharedNumberRevocation
{
    public function __construct(private readonly PDO $pdo) {}

    /**
     * Return true if an assignment was removed. Absent assignments are a no-op.
     * Stale assignments may be removed without an identity match. This method
     * does not itself authenticate a caller; future routes must do so.
     */
    public function revoke(int $actorId, int $userId, int $numberId, string $ipAddress = '', string $userAgent = ''): bool
    {
        if ($actorId < 1 || $userId < 1 || $numberId < 1) {
            throw new HttpException(422, 'invalid_assignment', 'Choose a valid account and sender number.');
        }
        $owns = !$this->pdo->inTransaction();
        $savepoint = null;
        if ($owns) {
            $this->pdo->beginTransaction();
        } else {
            $savepoint = 'assignment_revoke_' . bin2hex(random_bytes(8));
            $this->pdo->exec('SAVEPOINT ' . $savepoint);
        }
        try {
            // The current DB role/status, not a caller-supplied role, is checked
            // in the same transaction as the deletion and audit record.
            $admin = $this->pdo->prepare("SELECT 1 FROM users WHERE id=:id AND status='active' AND role='super_admin' LIMIT 1");
            $admin->execute([':id'=>$actorId]);
            if ($admin->fetchColumn() === false) {
                throw new HttpException(403, 'assignment_admin_required', 'A current super administrator is required.');
            }
            $removed = (new SharedNumberAssignments($this->pdo))->revoke($userId, $numberId);
            if ($removed) {
                // Numeric IDs identify the pair without storing the phone number.
                (new AuditLog($this->pdo))->record($actorId, 'sms_number.assignment_revoked', 'user_number',
                    $userId . ':' . $numberId, 'assignment', $ipAddress, $userAgent);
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
                    throw new RuntimeException('Assignment savepoint rollback failed; discard the caller transaction.', 0, $exception);
                }
            }
            throw $exception;
        }
    }
}
