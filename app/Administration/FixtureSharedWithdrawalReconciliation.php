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
 * withdrawal calls this. Does not authenticate callers or find live work.
 */
final class FixtureSharedWithdrawalReconciliation
{
    public function __construct(private readonly PDO $pdo) {}

    /**
     * Fixture-only bounded discovery and reconciliation in the same snapshot.
     * Refuses more than 100 pending/claimed rows rather than partially draining.
     * Sending and uncertain rows are counted, not cancelled. Does not discover
     * live queues, prove complete delivery cancellation, or authenticate callers.
     * @param list<int> $numberIds
     * @return array{withdrawal:array{assignments_removed:int,membership_removed:bool},notifications:array{examined:int,cancelled:int,eligible:int,skipped:int},sending:int,uncertain:int}
     */
    public function runDiscovered(int $actorId, int $userId, int $identityId, array $numberIds, bool $removeMembership): array
    {
        if ($actorId < 1 || $userId < 1 || $identityId < 1 || !array_is_list($numberIds)
            || count($numberIds) > 100 || ($numberIds === [] && !$removeMembership)) {
            throw new HttpException(422, 'invalid_shared_withdrawal', 'Choose an identity and a valid withdrawal.');
        }
        $numbers = [];
        foreach ($numberIds as $numberId) {
            if (!is_int($numberId) || $numberId < 1) throw new HttpException(422, 'invalid_shared_withdrawal', 'Choose valid sender numbers.');
            $numbers[$numberId] = true;
        }
        $owns = !$this->pdo->inTransaction();
        $savepoint = null;
        if ($owns) $this->pdo->beginTransaction();
        else {
            $savepoint = 'fixture_discover_' . bin2hex(random_bytes(8));
            $this->pdo->exec('SAVEPOINT ' . $savepoint);
        }
        try {
            $admin = $this->pdo->prepare("SELECT 1 FROM users WHERE id=:id AND role='super_admin' AND status='active'");
            $admin->execute([':id'=>$actorId]);
            if ($admin->fetchColumn() === false) throw new HttpException(403, 'membership_admin_required', 'A current super administrator is required.');
            if ((int) $this->pdo->query('PRAGMA foreign_keys')->fetchColumn() !== 1) throw new RuntimeException('Fixture discovery requires foreign keys.');
            // Unresolved fixture references for the target cannot be safely
            // assigned to an identity/number, so refuse rather than omit them.
            $orphans = $this->pdo->prepare("SELECT 1 FROM fixture_shared_notification_queue q
                LEFT JOIN shared_messages m ON m.id=q.shared_message_id
                LEFT JOIN shared_conversations c ON c.id=m.conversation_id
                LEFT JOIN provider_identities i ON i.id=c.identity_id
                LEFT JOIN sms_numbers n ON n.id=c.sms_number_id
                WHERE q.recipient_user_id=:user AND q.status IN ('pending','claimed','sending','uncertain')
                  AND (m.id IS NULL OR c.id IS NULL OR i.id IS NULL OR n.id IS NULL) LIMIT 1");
            $orphans->execute([':user'=>$userId]);
            if ($orphans->fetchColumn() !== false) throw new RuntimeException('Fixture queue references are incomplete.');
            $params = [':user'=>$userId, ':identity'=>$identityId];
            $numberFilter = '';
            if (!$removeMembership) {
                $markers = [];
                foreach (array_keys($numbers) as $index => $id) {
                    $marker = ':number' . $index;
                    $markers[] = $marker; $params[$marker] = $id;
                }
                $numberFilter = ' AND c.sms_number_id IN (' . implode(',', $markers) . ')';
            }
            $base = ' FROM fixture_shared_notification_queue q JOIN shared_messages m ON m.id=q.shared_message_id
                JOIN shared_conversations c ON c.id=m.conversation_id
                WHERE q.recipient_user_id=:user AND c.identity_id=:identity' . $numberFilter;
            $query = $this->pdo->prepare("SELECT q.id" . $base . " AND q.status IN ('pending','claimed') ORDER BY q.id LIMIT 101");
            $query->execute($params);
            $ids = array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
            if (count($ids) > 100) throw new HttpException(409, 'fixture_reconciliation_limit', 'Too many fixture rows for one withdrawal.');
            $inFlight = $this->pdo->prepare("SELECT COALESCE(SUM(q.status='sending'),0) AS sending, COALESCE(SUM(q.status='uncertain'),0) AS uncertain"
                . $base . " AND q.status IN ('sending','uncertain')");
            $inFlight->execute($params);
            $counts = $inFlight->fetch(PDO::FETCH_ASSOC);
            $result = $this->run($actorId, $userId, $identityId, array_keys($numbers), $removeMembership, $ids);
            $result['sending'] = (int) $counts['sending'];
            $result['uncertain'] = (int) $counts['uncertain'];
            if ($owns) $this->pdo->commit();
            else $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            return $result;
        } catch (Throwable $exception) {
            if ($owns) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            } else {
                try {
                    $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                    $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
                } catch (Throwable $rollbackError) {
                    throw new RuntimeException('Fixture discovery rollback failed; discard the caller transaction.', 0, $exception);
                }
            }
            throw $exception;
        }
    }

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
