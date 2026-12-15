<?php
declare(strict_types=1);

namespace SmsApp\NetSapiens;

use SmsApp\NetSapiens\DTO\ApiVersion;
use SmsApp\NetSapiens\DTO\ConnectionTestResult;
use SmsApp\NetSapiens\DTO\TokenTestResult;

/** Provider boundary for authentication, event subscriptions, and message synchronization. */
interface MessagingProviderInterface
{
    public function fetchApiVersion(): ApiVersion;

    public function testConnection(): ConnectionTestResult;

    public function testToken(): TokenTestResult;

    /** @return array<string|int, mixed> */
    public function listSubscriptions(int $start = 1, int $limit = 100): array;

    /** @param array<string, mixed> $payload @return array<string|int, mixed> */
    public function createSubscription(array $payload): array;

    /** @return array<string|int, mixed> */
    public function getSubscription(string $id): array;

    /** @param array<string, mixed> $payload @return array<string|int, mixed> */
    public function updateSubscription(string $id, array $payload): array;

    /** @return array<string|int, mixed> */
    public function deleteSubscription(string $id): array;

    /** @return array<string|int, mixed> */
    public function listMessageSessions(string $domain, string $user, int $limit = 100): array;

    /** @return array<string|int, mixed> */
    public function listMessages(string $domain, string $user, string $sessionId, int $limit = 100): array;

    /**
     * Send using the documented v44.4 message-session POST operation. A null session ID
     * starts a session with the documented POST /messages operation.
     * @param array<string, mixed> $payload
     * @return array<string|int, mixed>
     */
    public function sendMessage(string $domain, string $user, ?string $sessionId, array $payload): array;
}
