<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use SmsApp\Support\HttpException;
use Throwable;

/**
 * Shared-state operations on the authoritative owner's conversation.
 * Not routed or enabled: listing, sending, media, exports, sync and notifications
 * must be protected before shared identities can be exposed.
 */
final class SharedInboxService
{
    private readonly SharedConversationAccess $access;
    private readonly InboxService $inbox;

    public function __construct(private readonly PDO $pdo)
    {
        $this->access = new SharedConversationAccess($pdo);
        $this->inbox = new InboxService($pdo);
    }

    /** @return array<string,mixed> */
    public function thread(int $actorId, int $ownerId, string $sessionId, array $filters, ?string $cursor = null, int $limit = 50): array
    {
        return $this->authorized($actorId, $ownerId, $sessionId,
            fn (): array => $this->inbox->thread($ownerId, $sessionId, $filters, $cursor, $limit));
    }

    public function setReadStatus(int $actorId, int $ownerId, string $sessionId, bool $unread): void
    {
        $this->authorized($actorId, $ownerId, $sessionId,
            fn () => $this->inbox->setReadStatus($ownerId, $sessionId, $unread));
    }

    public function moveToFolder(int $actorId, int $ownerId, string $sessionId, string $folderKey): void
    {
        $this->authorized($actorId, $ownerId, $sessionId,
            fn () => $this->inbox->moveToFolder($ownerId, $sessionId, $folderKey));
    }

    private function authorized(int $actorId, int $ownerId, string $sessionId, callable $action): mixed
    {
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            if ($this->access->resolve($actorId, $ownerId, $sessionId) === null) {
                // Do not reveal whether another user's conversation exists.
                throw new HttpException(404, 'session_not_found', 'The conversation could not be found.');
            }
            $result = $action();
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
            return $result;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }
}
