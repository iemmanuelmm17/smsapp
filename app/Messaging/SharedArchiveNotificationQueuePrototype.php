<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Test-fixture-only experiment. The fixture queue table is deliberately NOT
 * created by any migration. No route, webhook, worker, or SMTP path uses it.
 * Not a production queue: no real delivery, production retry or cancellation,
 * consent, history migration, claim expiry, crash recovery, or exactly-once guarantee exists.
 */
final class SharedArchiveNotificationQueuePrototype
{
    private readonly SharedArchiveNotificationEligibility $eligibility;

    public function __construct(private readonly PDO $pdo)
    {
        $this->eligibility = new SharedArchiveNotificationEligibility($pdo);
    }

    /**
     * Insert at most one fixture record per currently eligible message/user.
     * Caller-supplied message IDs are not proof of a new provider event. A
     * caller owning the surrounding transaction must roll back on any error.
     * @return int Number of newly inserted fixture records.
     */
    public function enqueue(int $messageId): int
    {
        return $this->inTransaction(function () use ($messageId): int {
            $this->assertFixture();
            $recipients = $this->eligibility->recipients($messageId);
            $insert = $this->pdo->prepare(
                "INSERT INTO fixture_shared_notification_queue (shared_message_id,recipient_user_id,status,created_at)
                 VALUES (:message_id,:user_id,'pending',:created_at)
                 ON CONFLICT(shared_message_id,recipient_user_id) DO NOTHING"
            );
            $created = 0;
            $now = gmdate('Y-m-d\TH:i:s\Z');
            foreach ($recipients as $recipient) {
                $insert->execute([':message_id'=>$messageId, ':user_id'=>$recipient['user_id'], ':created_at'=>$now]);
                $created += $insert->rowCount();
            }
            return $created;
        });
    }

    /**
     * Point-in-time check for a pending fixture record, not permission to send.
     * Records are not claimed or changed, even if eligibility was revoked.
     * @return array{user_id:int,email:string}|null
     */
    public function pendingRecipient(int $fixtureId): ?array
    {
        return $this->inTransaction(function () use ($fixtureId): ?array {
            $this->assertFixture();
            if ($fixtureId < 1) return null;
            $query = $this->pdo->prepare(
                "SELECT shared_message_id,recipient_user_id FROM fixture_shared_notification_queue
                 WHERE id = :id AND status = 'pending' LIMIT 1"
            );
            $query->execute([':id'=>$fixtureId]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $this->eligibility->recipient((int) $row['shared_message_id'], (int) $row['recipient_user_id']) : null;
        });
    }

    /**
     * Claim one explicit pending fixture row if currently eligible. The token
     * is only a fixture ownership marker, not permission to send email. A
     * caller-owned transaction must be rolled back on exceptions.
     * @return array{token:string,recipient:array{user_id:int,email:string}}|null
     */
    public function claim(int $fixtureId): ?array
    {
        return $this->inTransaction(function () use ($fixtureId): ?array {
            $this->assertFixture();
            $recipient = $this->pendingRecipient($fixtureId);
            if ($recipient === null) return null;
            $token = bin2hex(random_bytes(16));
            $query = $this->pdo->prepare(
                "UPDATE fixture_shared_notification_queue SET status='claimed',claim_token=:token
                 WHERE id=:id AND status='pending' AND claim_token IS NULL"
            );
            $query->execute([':token'=>$token, ':id'=>$fixtureId]);
            return $query->rowCount() === 1 ? ['token'=>$token, 'recipient'=>$recipient] : null;
        });
    }

    /**
     * Recheck a token-bound claim at this transaction's snapshot. A successful
     * result cannot prevent revocation immediately after this method returns.
     * @return array{user_id:int,email:string}|null
     */
    public function claimedRecipient(int $fixtureId, string $token): ?array
    {
        return $this->inTransaction(function () use ($fixtureId, $token): ?array {
            $this->assertFixture();
            if ($fixtureId < 1 || preg_match('/^[a-f0-9]{32}$/D', $token) !== 1) return null;
            $query = $this->pdo->prepare(
                "SELECT shared_message_id,recipient_user_id FROM fixture_shared_notification_queue
                 WHERE id=:id AND status='claimed' AND claim_token=:token LIMIT 1"
            );
            $query->execute([':id'=>$fixtureId, ':token'=>$token]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $this->eligibility->recipient((int) $row['shared_message_id'], (int) $row['recipient_user_id']) : null;
        });
    }

    /**
     * Cancel a matching claimed fixture row only when its recipient is currently
     * ineligible. This is a terminal fixture decision, not production policy;
     * it does not cancel an SMTP operation or prevent races after a recheck.
     * A caller-owned transaction must be rolled back on exceptions.
     */
    public function cancelClaimIfIneligible(int $fixtureId, string $token): bool
    {
        return $this->inTransaction(function () use ($fixtureId, $token): bool {
            $this->assertFixture();
            if ($fixtureId < 1 || preg_match('/^[a-f0-9]{32}$/D', $token) !== 1) return false;
            $query = $this->pdo->prepare(
                "SELECT shared_message_id,recipient_user_id FROM fixture_shared_notification_queue
                 WHERE id=:id AND status='claimed' AND claim_token=:token LIMIT 1"
            );
            $query->execute([':id'=>$fixtureId, ':token'=>$token]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || $this->eligibility->recipient((int) $row['shared_message_id'], (int) $row['recipient_user_id']) !== null) {
                return false;
            }
            $update = $this->pdo->prepare(
                "UPDATE fixture_shared_notification_queue SET status='cancelled',claim_token=NULL
                 WHERE id=:id AND status='claimed' AND claim_token=:token"
            );
            $update->execute([':id'=>$fixtureId, ':token'=>$token]);
            return $update->rowCount() === 1;
        });
    }

    /**
     * Commit a fixture-only attempt-start marker after rechecking the recipient.
     * No SMTP operation occurs here. Refuse caller-owned transactions so the
     * marker is committed before returning to a hypothetical caller.
     * @return array{user_id:int,email:string}|null
     */
    public function beginAttempt(int $fixtureId, string $token): ?array
    {
        if ($this->pdo->inTransaction()) {
            throw new RuntimeException('An attempt marker requires its own transaction.');
        }
        return $this->inTransaction(function () use ($fixtureId, $token): ?array {
            $this->assertFixture();
            $recipient = $this->claimedRecipient($fixtureId, $token);
            if ($recipient === null) return null;
            $query = $this->pdo->prepare(
                "UPDATE fixture_shared_notification_queue SET status='sending'
                 WHERE id=:id AND status='claimed' AND claim_token=:token"
            );
            $query->execute([':id'=>$fixtureId, ':token'=>$token]);
            return $query->rowCount() === 1 ? $recipient : null;
        });
    }

    /**
     * Store a synthetic transport outcome for an already-started fixture
     * attempt. 'accepted' is only a caller assertion, not proof of delivery;
     * 'unknown' stays uncertain. This method does not contact a transport.
     */
    public function finishAttempt(int $fixtureId, string $token, string $outcome): bool
    {
        if ($this->pdo->inTransaction()) {
            throw new RuntimeException('An attempt outcome requires its own transaction.');
        }
        return $this->inTransaction(function () use ($fixtureId, $token, $outcome): bool {
            $this->assertFixture();
            if ($fixtureId < 1 || preg_match('/^[a-f0-9]{32}$/D', $token) !== 1
                || !in_array($outcome, ['accepted', 'unknown'], true)) return false;
            $status = $outcome === 'accepted' ? 'sent' : 'uncertain';
            $query = $this->pdo->prepare(
                "UPDATE fixture_shared_notification_queue SET status=:status,claim_token=NULL
                 WHERE id=:id AND status='sending' AND claim_token=:token"
            );
            $query->execute([':status'=>$status, ':id'=>$fixtureId, ':token'=>$token]);
            return $query->rowCount() === 1;
        });
    }

    /**
     * Record an ambiguous fixture outcome without attempting delivery. This
     * terminal-to-automatic-processing state is not proof that anything was
     * sent; a matching claim token is required to change the row.
     */
    public function markUncertain(int $fixtureId, string $token): bool
    {
        return $this->inTransaction(function () use ($fixtureId, $token): bool {
            $this->assertFixture();
            if ($fixtureId < 1 || preg_match('/^[a-f0-9]{32}$/D', $token) !== 1) return false;
            $query = $this->pdo->prepare(
                "UPDATE fixture_shared_notification_queue SET status='uncertain',claim_token=NULL
                 WHERE id=:id AND status='claimed' AND claim_token=:token"
            );
            $query->execute([':id'=>$fixtureId, ':token'=>$token]);
            return $query->rowCount() === 1;
        });
    }

    /**
     * Explicitly requeue an uncertain fixture row after acknowledging duplicate
     * risk and rechecking eligibility. This is not caller authorization, a
     * retry policy, or evidence that SMTP did or did not accept a message.
     * A caller-owned transaction must be rolled back on errors.
     */
    public function retryUncertain(int $fixtureId, bool $confirmDuplicateRisk): bool
    {
        return $this->inTransaction(function () use ($fixtureId, $confirmDuplicateRisk): bool {
            $this->assertFixture();
            if ($fixtureId < 1 || !$confirmDuplicateRisk) return false;
            $query = $this->pdo->prepare(
                "SELECT shared_message_id,recipient_user_id FROM fixture_shared_notification_queue
                 WHERE id=:id AND status='uncertain' LIMIT 1"
            );
            $query->execute([':id'=>$fixtureId]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || $this->eligibility->recipient((int) $row['shared_message_id'], (int) $row['recipient_user_id']) === null) {
                return false;
            }
            $update = $this->pdo->prepare(
                "UPDATE fixture_shared_notification_queue SET status='pending',claim_token=NULL WHERE id=:id AND status='uncertain'"
            );
            $update->execute([':id'=>$fixtureId]);
            return $update->rowCount() === 1;
        });
    }

    /** Release only the matching fixture claim; this does not deliver or retry. */
    public function release(int $fixtureId, string $token): bool
    {
        return $this->inTransaction(function () use ($fixtureId, $token): bool {
            $this->assertFixture();
            if ($fixtureId < 1 || preg_match('/^[a-f0-9]{32}$/D', $token) !== 1) return false;
            $query = $this->pdo->prepare(
                "UPDATE fixture_shared_notification_queue SET status='pending',claim_token=NULL
                 WHERE id=:id AND status='claimed' AND claim_token=:token"
            );
            $query->execute([':id'=>$fixtureId, ':token'=>$token]);
            return $query->rowCount() === 1;
        });
    }

    /**
     * Cancel an existing pending fixture row if its recipient is not eligible
     * at this transaction's snapshot. This terminal fixture decision is not a
     * production policy or a claim/delivery operation. Caller-owned
     * transactions must be rolled back on any exception.
     */
    public function cancelIfIneligible(int $fixtureId): bool
    {
        return $this->inTransaction(function () use ($fixtureId): bool {
            $this->assertFixture();
            if ($fixtureId < 1) return false;
            $query = $this->pdo->prepare(
                "SELECT shared_message_id,recipient_user_id FROM fixture_shared_notification_queue
                 WHERE id = :id AND status = 'pending' LIMIT 1"
            );
            $query->execute([':id'=>$fixtureId]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || $this->eligibility->recipient((int) $row['shared_message_id'], (int) $row['recipient_user_id']) !== null) {
                return false;
            }
            $update = $this->pdo->prepare("UPDATE fixture_shared_notification_queue SET status='cancelled' WHERE id=:id AND status='pending'");
            $update->execute([':id'=>$fixtureId]);
            return $update->rowCount() === 1;
        });
    }

    /**
     * Fixture-only reconciliation of explicitly selected queue row IDs. Pending
     * and claimed rows can be cancelled only when currently ineligible; started
     * attempts (sending), uncertain outcomes and terminal rows are never touched.
     * The selected IDs are not authentication or a safe production work list.
     * A caller owning the transaction must roll back on every exception.
     *
     * @param list<int> $fixtureIds At most 100 positive IDs; duplicates collapse.
     * @return array{examined:int,cancelled:int,eligible:int,skipped:int}
     */
    public function cancelIneligibleBatch(array $fixtureIds): array
    {
        if (!array_is_list($fixtureIds) || count($fixtureIds) > 100) {
            throw new \InvalidArgumentException('Choose at most 100 fixture rows.');
        }
        $unique = [];
        foreach ($fixtureIds as $id) {
            if (!is_int($id) || $id < 1) throw new \InvalidArgumentException('Choose valid fixture rows.');
            $unique[$id] = true;
        }
        return $this->inTransaction(function () use ($unique): array {
            $this->assertFixture();
            $result = ['examined'=>0,'cancelled'=>0,'eligible'=>0,'skipped'=>0];
            $query = $this->pdo->prepare("SELECT shared_message_id,recipient_user_id,status FROM fixture_shared_notification_queue
                WHERE id=:id AND status IN ('pending','claimed') LIMIT 1");
            $update = $this->pdo->prepare("UPDATE fixture_shared_notification_queue SET status='cancelled',claim_token=NULL
                WHERE id=:id AND status=:status");
            foreach (array_keys($unique) as $id) {
                $result['examined']++;
                $query->execute([':id'=>$id]);
                $row = $query->fetch(PDO::FETCH_ASSOC);
                if (!is_array($row)) { $result['skipped']++; continue; }
                if ($this->eligibility->recipient((int) $row['shared_message_id'], (int) $row['recipient_user_id']) !== null) {
                    $result['eligible']++;
                    continue;
                }
                $update->execute([':id'=>$id, ':status'=>$row['status']]);
                if ($update->rowCount() !== 1) {
                    throw new RuntimeException('Fixture queue state changed during reconciliation.');
                }
                $result['cancelled']++;
            }
            return $result;
        });
    }

    private function assertFixture(): void
    {
        if ((int) $this->pdo->query('PRAGMA foreign_keys')->fetchColumn() !== 1
            || $this->pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='fixture_shared_notification_queue'")->fetchColumn() === false) {
            throw new RuntimeException('An isolated notification queue fixture with foreign keys is required.');
        }
    }

    private function inTransaction(callable $action): mixed
    {
        $owns = !$this->pdo->inTransaction();
        if ($owns) $this->pdo->beginTransaction();
        try {
            $result = $action();
            if ($owns) $this->pdo->commit();
            return $result;
        } catch (Throwable $exception) {
            if ($owns && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }
}
