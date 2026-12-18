<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use SmsApp\Support\HttpException;
use Throwable;

/**
 * Shared-state operations on the authoritative owner's conversation.
 * Not routed or enabled: listing, sending, media routes, exports, sync and
 * notifications must be integrated before shared identities can be exposed.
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

    /** @return array<string,mixed> */
    public function conversationSnapshot(int $actorId, int $ownerId, string $sessionId): array
    {
        return $this->authorized($actorId, $ownerId, $sessionId,
            fn (): array => (new ConversationExportService($this->pdo))->conversation($ownerId, $sessionId));
    }

    /** @return array<string,mixed>|null */
    public function mediaPreview(int $actorId, int $ownerId, string $sessionId, int $mediaId): ?array
    {
        return $this->authorized($actorId, $ownerId, $sessionId, function () use ($ownerId, $sessionId, $mediaId): ?array {
            $this->assertMediaInConversation($ownerId, $sessionId, $mediaId);
            return (new MediaStorage($this->pdo))->preview($ownerId, $mediaId);
        });
    }

    /** @return array<string,mixed>|null */
    public function mediaDownload(int $actorId, int $ownerId, string $sessionId, int $mediaId): ?array
    {
        return $this->authorized($actorId, $ownerId, $sessionId, function () use ($ownerId, $sessionId, $mediaId): ?array {
            $this->assertMediaInConversation($ownerId, $sessionId, $mediaId);
            return (new MediaStorage($this->pdo))->download($ownerId, $mediaId);
        });
    }

    private function assertMediaInConversation(int $ownerId, string $sessionId, int $mediaId): void
    {
        $query = $this->pdo->prepare(
            "SELECT 1 FROM media a
             JOIN sessions_cache s ON s.owner_user_id = a.owner_user_id AND s.session_id = :session_id
             WHERE a.id = :media_id AND a.owner_user_id = :owner_id
               AND s.local_deleted_at IS NULL AND s.remote_deleted_at IS NULL
               AND (EXISTS (SELECT 1 FROM messages m
                        WHERE m.id = a.message_id AND m.owner_user_id = a.owner_user_id
                          AND m.session_id = s.session_id AND m.deleted_at IS NULL)
                    OR EXISTS (SELECT 1 FROM message_media mm
                        JOIN messages m ON m.id = mm.message_id AND m.owner_user_id = mm.owner_user_id
                        WHERE mm.media_id = a.id AND mm.owner_user_id = a.owner_user_id
                          AND m.session_id = s.session_id AND m.deleted_at IS NULL)) LIMIT 1"
        );
        $query->execute([':owner_id' => $ownerId, ':session_id' => $sessionId, ':media_id' => $mediaId]);
        if ($query->fetchColumn() === false) {
            throw new HttpException(404, 'media_not_found', 'The attachment could not be found.');
        }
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
