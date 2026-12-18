<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use SmsApp\Support\HttpException;
use Throwable;

/**
 * Fixture-only, non-routed notification data experiment. The recipient ID is
 * not caller authentication. No queue, rendering, delivery or secure links.
 */
final class SharedArchiveNotificationPreview
{
    private const MAX_FIELD_BYTES = 8192;
    private readonly SharedArchiveNotificationEligibility $eligibility;

    public function __construct(private readonly PDO $pdo)
    {
        $this->eligibility = new SharedArchiveNotificationEligibility($pdo);
    }

    /**
     * Return only the triggering inbound message, not inferred prior history.
     * Eligibility and content use one DB snapshot, but access can change after
     * this method returns; it is not authorization to deliver or retry email.
     * @return array{recipient:array{user_id:int,email:string},message:array<string,mixed>}|null
     */
    public function forRecipient(int $messageId, int $recipientId): ?array
    {
        if ($messageId < 1 || $recipientId < 1) {
            return null;
        }
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $recipient = $this->eligibility->recipient($messageId, $recipientId);
            $result = null;
            if ($recipient !== null) {
                // Limit selected text in SQLite before loading it into PHP.
                $query = $this->pdo->prepare(
                    "SELECT id, conversation_id, type, text, from_num, to_num, occurred_at
                     FROM shared_messages
                     WHERE id = :id AND direction = 'inbound' AND deleted_at IS NULL
                       AND length(CAST(type AS BLOB)) + length(CAST(text AS BLOB)) +
                           length(CAST(from_num AS BLOB)) + length(CAST(to_num AS BLOB)) +
                           length(CAST(occurred_at AS BLOB)) <= :max_bytes LIMIT 1"
                );
                $query->bindValue(':id', $messageId, PDO::PARAM_INT);
                $query->bindValue(':max_bytes', self::MAX_FIELD_BYTES, PDO::PARAM_INT);
                $query->execute();
                $message = $query->fetch(PDO::FETCH_ASSOC);
                if (!is_array($message)) {
                    throw new HttpException(413, 'shared_notification_preview_too_large', 'The notification preview is too large.');
                }
                $message['id'] = (int) $message['id'];
                $message['conversation_id'] = (int) $message['conversation_id'];
                $result = ['recipient' => $recipient, 'message' => $message];
            }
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
