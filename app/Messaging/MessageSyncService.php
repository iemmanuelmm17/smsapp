<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use SmsApp\NetSapiens\MessagingProviderInterface;
use SmsApp\Support\HttpException;

/** Bounded provider pull used to repair sessions/messages missed by event delivery. */
final class MessageSyncService
{
    private const SESSION_LIMIT = 25;
    private const MESSAGE_LIMIT = 100;

    public function __construct(
        private readonly PDO $pdo,
        private readonly MessagingProviderInterface $provider,
        private readonly WebhookEventProcessor $processor
    ) {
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

    /** @return list<array<string|int, mixed>> */
    private function collection(array $response): array
    {
        foreach (['data', 'items', 'results'] as $key) {
            if (isset($response[$key]) && is_array($response[$key])) {
                $response = $response[$key];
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
