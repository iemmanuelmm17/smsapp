<?php
declare(strict_types=1);

namespace SmsApp\Administration;

use PDO;
use RuntimeException;
use SmsApp\Messaging\SharedArchiveNotificationQueuePrototype;
use SmsApp\Support\HttpException;
use Throwable;

/**
 * Test-only composition; no migrated fixture table, route, worker, SMTP or live
 * withdrawal calls this. Does not authenticate callers or find all work.
 */
final class FixtureSharedWithdrawalReconciliation
{
    public function __construct(private readonly PDO $pdo) {}

    /**
     * Atomically withdraw and reconcile only explicitly selected fixture rows.
     * IDs must belong to the target, identity, and (unless removing the whole
     * membership) one of the selected numbers. In-flight work is not cancelled.
     * Caller-owned transactions retain changes only until caller commit/rollback.
     *
     * @param list<int> $numberIds
     * @param list<int> $fixtureIds At most 100 IDs, duplicates collapsed.
     * @return array{withdrawal:array{assignments_removed:int,membership_removed:bool},notifications:array{examined:int,cancelled:int,eligible:int,skipped:int}}
     */
    public function run(int $actorId, int $userId, int $identityId, array $numberIds, bool $removeMembership, array $fixtureIds): array
    {
        if (!array_is_list($fixtureIds) || count($fixtureIds) > 100) {
            throw new HttpException(422, 'invalid_fixture_selection', 'Choose at most 100 fixture rows.');
        }
        $unique = [];
        foreach ($fixtureIds as $id) {
            if (!is_int($id) || $id < 1) throw new HttpException(422, 'invalid_fixture_selection', 'Choose valid fixture rows.');
            $unique[$id] = true;
        }
        $owns = !$this->pdo->inTransaction();
        $savepoint = null;
        if ($owns) $this->pdo->beginTransaction();
        else {
            $savepoint = 'fixture_withdraw_' . bin2hex(random_bytes(8));
            $this->pdo->exec('SAVEPOINT ' . $savepoint);
        }
        try {
            // Withdrawal validates actor, numbers and identity before the
            // scoped fixture lookup; all its changes are rolled back on error.
            $withdrawal = (new SharedAccessWithdrawal($this->pdo))->revoke($actorId, $userId, $identityId, $numberIds, $removeMembership);
            $lookup = $this->pdo->prepare('SELECT c.sms_number_id FROM fixture_shared_notification_queue q
                JOIN shared_messages m ON m.id=q.shared_message_id
                JOIN shared_conversations c ON c.id=m.conversation_id
                WHERE q.id=:id AND q.recipient_user_id=:user AND c.identity_id=:identity LIMIT 1');
            foreach (array_keys($unique) as $id) {
                $lookup->execute([':id'=>$id, ':user'=>$userId, ':identity'=>$identityId]);
                $number = $lookup->fetchColumn();
                if ($number === false || (!$removeMembership && !in_array((int) $number, $numberIds, true))) {
                    throw new HttpException(422, 'invalid_fixture_selection', 'Choose fixture rows within the withdrawal scope.');
                }
            }
            $notifications = (new SharedArchiveNotificationQueuePrototype($this->pdo))->cancelIneligibleBatch(array_keys($unique));
            if ($owns) $this->pdo->commit();
            else $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            return ['withdrawal'=>$withdrawal, 'notifications'=>$notifications];
        } catch (Throwable $exception) {
            if ($owns) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            } else {
                try {
                    $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                    $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
                } catch (Throwable $rollbackError) {
                    throw new RuntimeException('Fixture rollback failed; discard the caller transaction.', 0, $exception);
                }
            }
            throw $exception;
        }
    }
}
