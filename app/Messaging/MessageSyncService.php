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
    private const SESSION_LIMIT = 25;
    private const MESSAGE_LIMIT = 100;
    private const HISTORY_PAGE_SIZE = 25;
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
    public function reconcile(int $ownerId): array
    {
        $linkQuery = $this->pdo->prepare('SELECT ns_user, ns_domain FROM user_ns_links WHERE user_id = :user_id LIMIT 1');
        $linkQuery->execute([':user_id' => $ownerId]);
        $link = $linkQuery->fetch();
        if (!is_array($link)) {
            throw new HttpException(409, 'netsapiens_link_required', 'A NetSapiens user and domain link is required before synchronization.');
        }

        $before = $this->processor->processPending($ownerId, 100);
        $sessions = $this->collection($this->provider->listMessageSessions(
            (string) $link['ns_domain'],
            (string) $link['ns_user'],
            self::SESSION_LIMIT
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

        foreach (array_slice($sessions, 0, self::SESSION_LIMIT) as $session) {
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
