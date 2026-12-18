<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;

/**
 * Resolve a reply's provider identity without sending. Not connected to the
 * live composer or workers until the shared queue and sync model are ready.
 */
final class SharedReplySender
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array<string,mixed>|null */
    public function resolve(int $actorId, int $ownerId, string $sessionId, int $numberId): ?array
    {
        if ($numberId < 1) return null;
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            $access = (new SharedConversationAccess($this->pdo))->resolve($actorId, $ownerId, $sessionId);
            $result = null;
            if ($access !== null && $access['sms_number_id'] === $numberId) {
                foreach ((new MultiIdentitySenderAccess($this->pdo))->assignedNumbers($actorId, true) as $sender) {
                    if ((int) $sender['id'] === $numberId) {
                        $result = $sender;
                        break;
                    }
                }
            }
            if ($ownsTransaction) $this->pdo->commit();
            return $result;
        } catch (\Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }
}
