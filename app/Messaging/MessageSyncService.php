<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use SmsApp\NetSapiens\MessagingProviderInterface;
use SmsApp\NetSapiens\ProviderMediaFetcherInterface;
use SmsApp\Support\HttpException;

/** Bounded provider pull used to repair sessions/messages missed by event delivery. */
final class MessageSyncService
{
    private const DEFAULT_SESSION_LIMIT = 25;
    private const MAX_SESSION_LIMIT = 100;
    private const MESSAGE_LIMIT = 100;
    private const HISTORY_PAGE_SIZE = 25;
    private const MEDIA_RETRY_PAGE_SIZE = 100;
    private const MEDIA_RETRY_MAX_PAGES = 10;
    private const MAX_HISTORY_START = 1_000_000;
    private readonly ?ProviderMediaImporter $providerMediaImporter;

    public function __construct(
        private readonly PDO $pdo,
        private readonly MessagingProviderInterface $provider,
        private readonly WebhookEventProcessor $processor
    ) {
        $this->providerMediaImporter = $provider instanceof ProviderMediaFetcherInterface
            ? new ProviderMediaImporter($pdo, $provider)
            : null;
    }

    /** @return array{sessions: int, messages: int, event_processed: int, event_ignored: int, errors: int} */
    public function reconcile(int $ownerId, int $sessionLimit = self::DEFAULT_SESSION_LIMIT): array
    {
        $linkQuery = $this->pdo->prepare('SELECT ns_user, ns_domain FROM user_ns_links WHERE user_id = :user_id LIMIT 1');
        $linkQuery->execute([':user_id' => $ownerId]);
        $link = $linkQuery->fetch();
        if (!is_array($link)) {
            throw new HttpException(409, 'netsapiens_link_required', 'A NetSapiens user and domain link is required before synchronization.');
        }

        $sessionLimit = max(1, min(self::MAX_SESSION_LIMIT, $sessionLimit));
        $before = $this->processor->processPending($ownerId, 100);
        $sessions = $this->collection($this->provider->listMessageSessions(
            (string) $link['ns_domain'],
            (string) $link['ns_user'],
            $sessionLimit
        ));
        $counts = [
            'sessions' => 0,
            'messages' => 0,
            'event_processed' => $before['processed'],
            'event_ignored' => $before['ignored'],
            'errors' => $before['failed'],
        ];
        $syncedAt = gmdate('Y-m-d\TH:i:s\Z');
        $mediaImportAttempts = 0;

        foreach (array_slice($sessions, 0, $sessionLimit) as $session) {
            if (!is_array($session) || array_is_list($session)) {
                continue;
            }
            if (!$this->processor->applyReconciledSession($ownerId, $link, $session, $syncedAt)) {
                continue;
            }
            $counts['sessions']++;
            $sessionId = $this->sessionId($session);
            if ($sessionId === '') {
                continue;
            }
            try {
                $messages = $this->collection($this->provider->listMessages(
                    (string) $link['ns_domain'],
                    (string) $link['ns_user'],
                    $sessionId,
                    self::MESSAGE_LIMIT
                ));
            } catch (\Throwable) {
                $counts['errors']++;
                continue;
            }
            foreach (array_slice($messages, 0, self::MESSAGE_LIMIT) as $message) {
                if (!is_array($message) || array_is_list($message)) {
                    continue;
                }
                $message['domain'] ??= (string) $link['ns_domain'];
                $message['user'] ??= (string) $link['ns_user'];
                $message['messagesession-id'] ??= $sessionId;
                if ($this->processor->applyReconciledMessage($ownerId, $link, $message, $syncedAt)) {
                    $counts['messages']++;
                }
                try {
                    $this->providerMediaImporter?->importForMessage($ownerId, $message, $mediaImportAttempts);
                } catch (\Throwable) {
                    // A private-media import must not prevent the provider snapshot from loading.
                }
            }
        }

        $after = $this->processor->processPending($ownerId, 100);
        $counts['event_processed'] += $after['processed'];
        $counts['event_ignored'] += $after['ignored'];
        $counts['errors'] += $after['failed'];
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $update = $this->pdo->prepare('UPDATE ns_subscriptions SET last_reconciled_at = :reconciled_at, updated_at = :updated_at WHERE owner_user_id = :owner_user_id');
        $update->execute([':reconciled_at' => $now, ':updated_at' => $now, ':owner_user_id' => $ownerId]);
        return $counts;
    }

    public function hasLinkedIdentity(int $ownerId): bool
    {
        if ($ownerId < 1) {
            return false;
        }
        $query = $this->pdo->prepare('SELECT 1 FROM user_ns_links WHERE user_id = :owner_id LIMIT 1');
        $query->execute([':owner_id' => $ownerId]);
        return $query->fetchColumn() !== false;
    }

    /**
     * Cache one bounded provider page for an owner-scoped conversation.
     * @return array{provider_count: int, applied_count: int, has_more: bool, next_start: int}
     */
    public function loadOlderMessages(int $ownerId, string $sessionId, int $start): array
    {
        if ($ownerId < 1 || $sessionId === '' || strlen($sessionId) > 255
            || preg_match('/^[A-Za-z0-9._@+-]+$/D', $sessionId) !== 1) {
            throw new HttpException(422, 'invalid_history_request', 'Choose a valid conversation to load older messages.');
        }
        $start = max(1, min(self::MAX_HISTORY_START, $start));

        $linkQuery = $this->pdo->prepare('SELECT ns_user, ns_domain FROM user_ns_links WHERE user_id = :user_id LIMIT 1');
        $linkQuery->execute([':user_id' => $ownerId]);
        $link = $linkQuery->fetch();
        if (!is_array($link)) {
            throw new HttpException(409, 'netsapiens_link_required', 'A linked NetSapiens identity is required to load older messages.');
        }

        $sessionQuery = $this->pdo->prepare(
            'SELECT ns_domain FROM sessions_cache WHERE owner_user_id = :owner_id AND session_id = :session_id LIMIT 1'
        );
        $sessionQuery->execute([':owner_id' => $ownerId, ':session_id' => $sessionId]);
        $sessionDomain = $sessionQuery->fetchColumn();
        if (!is_string($sessionDomain)) {
            throw new HttpException(404, 'session_not_found', 'That conversation could not be found.');
        }
        if (strcasecmp($sessionDomain, (string) $link['ns_domain']) !== 0) {
            throw new HttpException(409, 'session_provider_mismatch', 'The selected conversation is not available under the linked provider identity.');
        }

        $providerMessages = $this->collection($this->provider->listMessages(
            (string) $link['ns_domain'],
            (string) $link['ns_user'],
            $sessionId,
            self::HISTORY_PAGE_SIZE,
            $start
        ));
        $providerCount = count($providerMessages);
        $syncedAt = gmdate('Y-m-d\TH:i:s\Z');
        $mediaImportAttempts = 0;
        $applied = 0;
        foreach ($providerMessages as $message) {
            if (!is_array($message) || array_is_list($message)) {
                continue;
            }
            $message['domain'] ??= (string) $link['ns_domain'];
            $message['user'] ??= (string) $link['ns_user'];
            $message['messagesession-id'] ??= $sessionId;
            if ($this->processor->applyReconciledMessage($ownerId, $link, $message, $syncedAt)) {
                $applied++;
            }
            try {
                $this->providerMediaImporter?->importForMessage($ownerId, $message, $mediaImportAttempts);
            } catch (\Throwable) {
                // A private-media import must not prevent the provider history page from loading.
            }
        }
        return [
            'provider_count' => $providerCount,
            'applied_count' => $applied,
            'has_more' => $providerCount === self::HISTORY_PAGE_SIZE && $start + $providerCount <= self::MAX_HISTORY_START,
            'next_start' => min(self::MAX_HISTORY_START, $start + $providerCount),
        ];
    }

    /**
     * Explicitly refresh private media for one already-cached message by looking
     * for its provider ID in a bounded scan of that owner's conversation history.
     * @return 'imported'|'missing_url'|'unavailable'|'rejected'|'not_found'
     */
    public function retryProviderMediaForMessage(int $ownerId, int $messageId): string
    {
        if ($ownerId < 1 || $messageId < 1) {
            throw new HttpException(422, 'invalid_media_retry', 'Choose a valid message to refresh.');
        }
        if ($this->providerMediaImporter === null) {
            throw new HttpException(503, 'provider_media_unavailable', 'Provider media refresh is unavailable for this connection.');
        }

        $messageQuery = $this->pdo->prepare(
            'SELECT ns_message_id, session_id, direction, type, media_type
             FROM messages WHERE owner_user_id = :owner_id AND id = :message_id LIMIT 1'
        );
        $messageQuery->execute([':owner_id' => $ownerId, ':message_id' => $messageId]);
        $message = $messageQuery->fetch(PDO::FETCH_ASSOC);
        if (!is_array($message)) {
            throw new HttpException(404, 'message_not_found', 'That message could not be found in your Inbox.');
        }
        if (!in_array((string) ($message['direction'] ?? ''), ['inbound', 'outbound'], true)
            || (strtolower((string) ($message['type'] ?? '')) !== 'mms'
                && !str_starts_with(strtolower((string) ($message['media_type'] ?? '')), 'image/'))) {
            throw new HttpException(422, 'message_has_no_media', 'That message does not have provider image metadata.');
        }
        if ($this->mediaStorage()->hasAvailableMessageMedia($ownerId, $messageId)) {
            return 'imported';
        }

        $providerMessageId = trim((string) ($message['ns_message_id'] ?? ''));
        $sessionId = trim((string) ($message['session_id'] ?? ''));
        if ($providerMessageId === '' || strlen($providerMessageId) > 255 || $sessionId === '' || strlen($sessionId) > 255) {
            return 'not_found';
        }
        $linkQuery = $this->pdo->prepare('SELECT ns_user, ns_domain FROM user_ns_links WHERE user_id = :owner_id LIMIT 1');
        $linkQuery->execute([':owner_id' => $ownerId]);
        $link = $linkQuery->fetch(PDO::FETCH_ASSOC);
        if (!is_array($link)) {
            throw new HttpException(409, 'netsapiens_link_required', 'A linked NetSapiens identity is required to refresh media.');
        }
        $sessionQuery = $this->pdo->prepare(
            'SELECT ns_domain FROM sessions_cache WHERE owner_user_id = :owner_id AND session_id = :session_id LIMIT 1'
        );
        $sessionQuery->execute([':owner_id' => $ownerId, ':session_id' => $sessionId]);
        $sessionDomain = $sessionQuery->fetchColumn();
        if (!is_string($sessionDomain)) {
            throw new HttpException(404, 'session_not_found', 'That conversation could not be found.');
        }
        if (strcasecmp($sessionDomain, (string) ($link['ns_domain'] ?? '')) !== 0) {
            throw new HttpException(409, 'session_provider_mismatch', 'That conversation is not available under the linked provider identity.');
        }

        for ($page = 0; $page < self::MEDIA_RETRY_MAX_PAGES; $page++) {
            $start = 1 + ($page * self::MEDIA_RETRY_PAGE_SIZE);
            try {
                $messages = $this->collection($this->provider->listMessages(
                    (string) $link['ns_domain'],
                    (string) $link['ns_user'],
                    $sessionId,
                    self::MEDIA_RETRY_PAGE_SIZE,
                    $start
                ));
            } catch (\Throwable) {
                throw new HttpException(502, 'provider_history_unavailable', 'The provider conversation history could not be checked right now. Try again later.');
            }
            $messages = array_slice($messages, 0, self::MEDIA_RETRY_PAGE_SIZE);
            foreach ($messages as $providerMessage) {
                if (!is_array($providerMessage) || array_is_list($providerMessage)) {
                    continue;
                }
                $candidateId = '';
                foreach (['id', 'message-id', 'message_id'] as $key) {
                    if (isset($providerMessage[$key]) && is_scalar($providerMessage[$key])) {
                        $candidateId = trim((string) $providerMessage[$key]);
                        break;
                    }
                }
                if ($candidateId === '' || !hash_equals($providerMessageId, $candidateId)) {
                    continue;
                }

                $providerMessage['domain'] = (string) $link['ns_domain'];
                $providerMessage['user'] = (string) $link['ns_user'];
                $providerMessage['messagesession-id'] = $sessionId;
                $fileAccessUrl = '';
                foreach (['file-access-url', 'file_access_url'] as $key) {
                    if (isset($providerMessage[$key]) && is_scalar($providerMessage[$key])) {
                        $fileAccessUrl = trim((string) $providerMessage[$key]);
                        break;
                    }
                }
                $retry = $this->pdo->prepare(
                    'UPDATE message_media_import_attempts SET result = \'unavailable\'
                     WHERE owner_user_id = :owner_id AND message_id = :message_id AND result <> \'pending\''
                );
                $retry->execute([':owner_id' => $ownerId, ':message_id' => $messageId]);
                $attempts = 0;
                $this->providerMediaImporter->importForMessage($ownerId, $providerMessage, $attempts);
                if ($this->mediaStorage()->hasAvailableMessageMedia($ownerId, $messageId)) {
                    return 'imported';
                }
                if ($fileAccessUrl === '') {
                    return 'missing_url';
                }
                $resultQuery = $this->pdo->prepare(
                    'SELECT result FROM message_media_import_attempts WHERE owner_user_id = :owner_id AND message_id = :message_id'
                );
                $resultQuery->execute([':owner_id' => $ownerId, ':message_id' => $messageId]);
                $result = $resultQuery->fetchColumn();
                return in_array($result, ['unavailable', 'rejected'], true) ? $result : 'unavailable';
            }
            if (count($messages) < self::MEDIA_RETRY_PAGE_SIZE) {
                break;
            }
        }
        return 'not_found';
    }

    private function mediaStorage(): MediaStorage
    {
        return new MediaStorage($this->pdo);
    }

    /** @return list<array<string|int, mixed>> */
    private function collection(array $response): array
    {
        for ($depth = 0; $depth < 3; $depth++) {
            if (array_is_list($response)) {
                break;
            }
            $unwrapped = false;
            foreach (['data', 'items', 'results'] as $key) {
                if (isset($response[$key]) && is_array($response[$key])) {
                    $response = $response[$key];
                    $unwrapped = true;
                    break;
                }
            }
            if (!$unwrapped) {
                break;
            }
        }
        if (array_is_list($response)) {
            return $response;
        }
        if ($this->sessionId($response) !== '' || isset($response['id'])) {
            return [$response];
        }
        return [];
    }

    private function sessionId(array $payload): string
    {
        foreach (['messagesession-id', 'messagesession_id', 'session-id', 'session_id'] as $key) {
            if (isset($payload[$key]) && is_scalar($payload[$key])) {
                $id = trim((string) $payload[$key]);
                if ($id !== '' && strlen($id) <= 255) {
                    return $id;
                }
            }
        }
        return '';
    }
}
