<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use SmsApp\NetSapiens\ProviderMediaFetcherInterface;
use Throwable;

/** Copies provider-hosted MMS images into owner-private storage after message rows exist. */
final class ProviderMediaImporter
{
    private const MAX_IMPORTS_PER_BATCH = 3;
    private const RETRY_SECONDS = 86_400;
    private const MAX_MEDIA_BYTES = 10_485_760;

    private readonly MediaStorage $media;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ProviderMediaFetcherInterface $provider
    ) {
        $this->media = new MediaStorage($pdo);
    }

    /** @param array<string|int, mixed> $providerMessage */
    public function importForMessage(int $ownerId, array $providerMessage, int &$attempts): void
    {
        if ($ownerId < 1 || $attempts >= self::MAX_IMPORTS_PER_BATCH) {
            return;
        }

        $fileAccessUrl = $this->providerText($providerMessage, ['file-access-url', 'file_access_url'], 4096);
        $providerMessageId = $this->providerText($providerMessage, ['id', 'message-id', 'message_id'], 255);
        $sessionId = $this->providerText(
            $providerMessage,
            ['messagesession-id', 'messagesession_id', 'session-id', 'session_id'],
            255
        );
        if ($providerMessageId === '' || $sessionId === '') {
            return;
        }

        $messageQuery = $this->pdo->prepare(
            'SELECT id, direction, type, media_type FROM messages
             WHERE owner_user_id = :owner_id AND ns_message_id = :provider_message_id
                AND session_id = :session_id LIMIT 1'
        );
        $messageQuery->execute([
            ':owner_id' => $ownerId,
            ':provider_message_id' => $providerMessageId,
            ':session_id' => $sessionId,
        ]);
        $message = $messageQuery->fetch(PDO::FETCH_ASSOC);
        if (!is_array($message)
            || !in_array((string) ($message['direction'] ?? ''), ['inbound', 'outbound'], true)
            || (strtolower((string) ($message['type'] ?? '')) !== 'mms'
                && !str_starts_with(strtolower((string) ($message['media_type'] ?? '')), 'image/'))
        ) {
            return;
        }

        $messageId = (int) ($message['id'] ?? 0);
        if ($messageId < 1 || $this->media->hasAvailableMessageMedia($ownerId, $messageId)) {
            return;
        }

        $attemptTime = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $attemptedAt = $attemptTime->format('Y-m-d\TH:i:s\Z');
        $retryBefore = $attemptTime->modify('-' . self::RETRY_SECONDS . ' seconds')
            ->format('Y-m-d\TH:i:s\Z');

        try {
            $claim = $this->pdo->prepare(
                'INSERT INTO message_media_import_attempts (owner_user_id, message_id, attempted_at, result)
                 VALUES (:owner_id, :message_id, :attempted_at, \'pending\')
                 ON CONFLICT(owner_user_id, message_id) DO UPDATE SET
                    attempted_at = excluded.attempted_at, result = \'pending\'
                 WHERE message_media_import_attempts.attempted_at <= :retry_before
                    OR message_media_import_attempts.result = \'unavailable\''
            );
            $claim->execute([
                ':owner_id' => $ownerId,
                ':message_id' => $messageId,
                ':attempted_at' => $attemptedAt,
                ':retry_before' => $retryBefore,
            ]);
            if ($claim->rowCount() !== 1) {
                return;
            }
        } catch (Throwable) {
            // Import attempts are best-effort; never fail delivery or history sync.
            return;
        }

        $result = 'unavailable';
        $createdMediaId = null;
        if ($fileAccessUrl !== '') {
            $attempts++;
            try {
                $asset = $this->provider->fetchProviderMedia($fileAccessUrl);
                if ($asset !== null) {
                    $mimeType = is_string($asset['mime_type'] ?? null)
                        ? strtolower(trim($asset['mime_type']))
                        : '';
                    $bytes = is_string($asset['bytes'] ?? null) ? $asset['bytes'] : '';
                    if (!in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true)
                        || $bytes === '' || strlen($bytes) > self::MAX_MEDIA_BYTES) {
                        $result = 'rejected';
                    } else {
                        $stored = $this->media->storeProviderImage($ownerId, $bytes);
                        $createdMediaId = (int) ($stored['id'] ?? 0);
                        if ($createdMediaId > 0 && $this->media->linkProviderImageToMessage($ownerId, $messageId, $createdMediaId)) {
                            $result = 'imported';
                        } else {
                            if ($createdMediaId > 0) {
                                $this->media->removeIfUnattached($ownerId, $createdMediaId);
                            }
                            $createdMediaId = null;
                            $result = $this->media->hasAvailableMessageMedia($ownerId, $messageId)
                                ? 'imported'
                                : 'unavailable';
                        }
                    }
                }
            } catch (Throwable) {
                $result = 'rejected';
                if ($createdMediaId !== null && $createdMediaId > 0) {
                    try {
                        $this->media->removeIfUnattached($ownerId, $createdMediaId);
                    } catch (Throwable) {
                        // A failed cleanup must not escape into message ingestion.
                    }
                }
            }
        }

        try {
            $finish = $this->pdo->prepare(
                'UPDATE message_media_import_attempts SET result = :result
                 WHERE owner_user_id = :owner_id AND message_id = :message_id AND attempted_at = :attempted_at'
            );
            $finish->execute([
                ':result' => $result,
                ':owner_id' => $ownerId,
                ':message_id' => $messageId,
                ':attempted_at' => $attemptedAt,
            ]);
        } catch (Throwable) {
            // Keep the successfully stored private image even if attempt bookkeeping fails.
        }
    }

    /** @param array<string|int, mixed> $payload @param list<string> $keys */
    private function providerText(array $payload, array $keys, int $maximum): string
    {
        foreach ($keys as $key) {
            if (!isset($payload[$key]) || !is_scalar($payload[$key])) {
                continue;
            }
            $value = trim((string) $payload[$key]);
            return strlen($value) <= $maximum ? $value : '';
        }
        return '';
    }
}
