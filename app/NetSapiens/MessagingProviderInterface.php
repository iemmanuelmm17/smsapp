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

    /**
     * Returns the linked user's contacts; providers may include shared_domain-tagged rows.
     * @return array<string|int, mixed>
     */
    public function listPersonalContacts(string $domain, string $user): array;

    /** @return array<string|int, mixed> */
    public function listSharedContacts(string $domain): array;

    /** @return array<string|int, mixed> */
    public function getPersonalContact(string $domain, string $user, string $contactId): array;

    /** @return array<string|int, mixed> */
    public function getSharedContact(string $domain, string $contactId): array;

    /** @param array<string, string> $payload @return array<string|int, mixed> */
    public function createPersonalContact(string $domain, string $user, array $payload): array;

    /** @param array<string, string> $payload @return array<string|int, mixed> */
    public function updatePersonalContact(string $domain, string $user, string $contactId, array $payload): array;

    /** @return array<string|int, mixed> */
    public function deletePersonalContact(string $domain, string $user, string $contactId): array;

    /** @param array<string, string> $payload @return array<string|int, mixed> */
    public function createSharedContact(string $domain, array $payload): array;

    /** @param array<string, string> $payload @return array<string|int, mixed> */
    public function updateSharedContact(string $domain, string $contactId, array $payload): array;

    /** @return array<string|int, mixed> */
    public function deleteSharedContact(string $domain, string $contactId): array;

    /** @return array<string|int, mixed> */
    public function listMessageSessions(string $domain, string $user, int $limit = 100): array;

    /** @return array<string|int, mixed> */
    public function listMessages(string $domain, string $user, string $sessionId, int $limit = 100, int $start = 1): array;

    /**
     * Send using the documented v44.4 message-session POST operation. A null session ID
     * starts a session with the documented POST /messages operation.
     * @param array<string, mixed> $payload
     * @return array<string|int, mixed>
     */
    public function sendMessage(string $domain, string $user, ?string $sessionId, array $payload): array;
}
