<?php
declare(strict_types=1);

namespace SmsApp\Administration;

use PDO;
use RuntimeException;
use SmsApp\Database\AuditLog;
use SmsApp\Messaging\PhoneNumber;
use SmsApp\Support\HttpException;
use Throwable;

/**
 * Fixture-only, non-routed many-identity assignment experiment. It does not
 * authenticate callers, change memberships, transfer ownership, secure legacy
 * paths or enable the shared inbox. Do not use it on production data.
 */
final class SharedNumberGrant
{
    public function __construct(private readonly PDO $pdo) {}

    /** Return true if inserted; repeated eligible assignments are a no-op. */
    public function grant(int $actorId, int $userId, int $numberId, string $ipAddress = '', string $userAgent = ''): bool
    {
        if ($actorId < 1 || $userId < 1 || $numberId < 1) {
            throw new HttpException(422, 'invalid_assignment', 'Choose a valid account and sender number.');
        }
        $owns = !$this->pdo->inTransaction();
        $savepoint = null;
        if ($owns) {
            $this->pdo->beginTransaction();
        } else {
            $savepoint = 'assignment_grant_' . bin2hex(random_bytes(8));
            $this->pdo->exec('SAVEPOINT ' . $savepoint);
        }
        try {
            $admin = $this->pdo->prepare("SELECT 1 FROM users WHERE id=:id AND role='super_admin' AND status='active' LIMIT 1");
            $admin->execute([':id'=>$actorId]);
            if ($admin->fetchColumn() === false) {
                throw new HttpException(403, 'assignment_admin_required', 'A current super administrator is required.');
            }
            $query = $this->pdo->prepare(
                "SELECT n.id, n.ns_number, i.ns_user, i.ns_domain
                 FROM users u JOIN provider_identity_memberships m ON m.user_id=u.id
                 JOIN provider_identities i ON i.id=m.identity_id
                 JOIN sms_numbers n ON n.owner_ns_user=i.ns_user AND n.ns_domain=i.ns_domain
                 WHERE u.id=:user_id AND u.status='active' AND n.id=:number_id AND n.active=1 LIMIT 1"
            );
            $query->execute([':user_id'=>$userId, ':number_id'=>$numberId]);
            $number = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($number) || ($key = $this->numberKey((string) $number['ns_number'])) === null) {
                throw new HttpException(409, 'assignment_not_eligible', 'The account and active sender number are not eligible for assignment.');
            }
            // Match archive access: equivalent numbers within one provider
            // identity are ambiguous, including inactive duplicates.
            $duplicates = $this->pdo->prepare('SELECT id,ns_number FROM sms_numbers WHERE owner_ns_user=:owner AND ns_domain=:domain');
            $duplicates->execute([':owner'=>$number['ns_user'], ':domain'=>$number['ns_domain']]);
            while ($candidate = $duplicates->fetch(PDO::FETCH_ASSOC)) {
                if ((int) $candidate['id'] !== $numberId && $this->numberKey((string) $candidate['ns_number']) === $key) {
                    throw new HttpException(409, 'assignment_ambiguous_number', 'The sender number is ambiguous and cannot be assigned.');
                }
            }
            $insert = $this->pdo->prepare(
                'INSERT INTO user_numbers (user_id,sms_number_id,assigned_by,assigned_at)
                 VALUES (:user_id,:number_id,:actor_id,:assigned_at)
                 ON CONFLICT(user_id,sms_number_id) DO NOTHING'
            );
            $insert->execute([':user_id'=>$userId, ':number_id'=>$numberId, ':actor_id'=>$actorId, ':assigned_at'=>gmdate('Y-m-d\TH:i:s\Z')]);
            $created = $insert->rowCount() === 1;
            if ($created) {
                (new AuditLog($this->pdo))->record($actorId, 'sms_number.assignment_granted', 'user_number',
                    $userId . ':' . $numberId, 'assignment', $ipAddress, $userAgent);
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
                    throw new RuntimeException('Assignment savepoint rollback failed; discard the caller transaction.', 0, $exception);
                }
            }
            throw $exception;
        }
    }

    private function numberKey(string $number): ?string
    {
        try {
            $number = PhoneNumber::normalize($number);
        } catch (HttpException) {
            return null;
        }
        return strlen($number) === 11 && str_starts_with($number, '1') ? substr($number, 1) : $number;
    }
}
