<?php
declare(strict_types=1);

namespace SmsApp\Tests\Fakes;

use SmsApp\NetSapiens\DTO\ApiVersion;
use SmsApp\NetSapiens\DTO\ConnectionTestResult;
use SmsApp\NetSapiens\DTO\TokenTestResult;
use SmsApp\NetSapiens\MessagingProviderInterface;
use SmsApp\NetSapiens\NetSapiensException;
use SmsApp\NetSapiens\ProviderMediaFetcherInterface;

final class FakeMessagingProvider implements MessagingProviderInterface, ProviderMediaFetcherInterface
{
    /** @var array<string, array<string, mixed>> */
    public array $subscriptions = [];
    public bool $omitCreatedSubscriptionExpiry = false;
    /** @var list<array<string, mixed>> */
    public array $personalContacts = [];
    /** @var list<array<string, mixed>> */
    public array $sharedContacts = [];
    public ?NetSapiensException $contactListFailure = null;
    public ?NetSapiensException $personalContactListFailure = null;
    public ?NetSapiensException $sharedContactListFailure = null;
    public bool $omitCreatedContactId = false;
    /** @var list<array<string, mixed>> */
    public array $messageSessions = [];
    /** @var array<string, list<array<string, mixed>>> */
    public array $messagesBySession = [];
    /** @var list<array{operation: string, id?: string, payload?: array, limit?: int, start?: int}> */
    public array $calls = [];
    /** @var list<array<string, mixed>|NetSapiensException> */
    public array $sendOutcomes = [];
    /** @var array<string, array{mime_type:string,bytes:string}|null> */
    public array $providerMediaAssets = [];
    /** @var list<string> */
    public array $providerMediaCalls = [];

    public function fetchApiVersion(): ApiVersion
    {
        return new ApiVersion('v44.4', 'pbx.example.invalid');
    }

    public function testConnection(): ConnectionTestResult
    {
        return new ConnectionTestResult(true, 'ok', 1);
    }

    public function testToken(): TokenTestResult
    {
        return new TokenTestResult(true, 'ok');
    }

    public function listSubscriptions(int $start = 1, int $limit = 100): array
    {
        $this->calls[] = ['operation' => 'listSubscriptions'];
        return array_slice(array_values($this->subscriptions), max(0, $start - 1), $limit);
    }

    public function createSubscription(array $payload): array
    {
        $id = 'sub-' . (count($this->subscriptions) + 1);
        $subscription = array_replace($payload, ['id' => $id, 'status' => 'active', 'error-count' => 0, 'posts-count' => 0]);
        if ($this->omitCreatedSubscriptionExpiry) {
            unset($subscription['subscription-expires-datetime']);
        }
        $this->subscriptions[$id] = $subscription;
        $this->calls[] = ['operation' => 'createSubscription', 'payload' => $payload];
        return $subscription;
    }

    public function getSubscription(string $id): array
    {
        $this->calls[] = ['operation' => 'getSubscription', 'id' => $id];
        if (!isset($this->subscriptions[$id])) {
            throw new NetSapiensException('not_found', 404);
        }
        return $this->subscriptions[$id];
    }

    public function updateSubscription(string $id, array $payload): array
    {
        $this->calls[] = ['operation' => 'updateSubscription', 'id' => $id, 'payload' => $payload];
        if (!isset($this->subscriptions[$id])) {
            throw new NetSapiensException('not_found', 404);
        }
        $this->subscriptions[$id] = array_replace($this->subscriptions[$id], $payload);
        return $this->subscriptions[$id];
    }

    public function deleteSubscription(string $id): array
    {
        $this->calls[] = ['operation' => 'deleteSubscription', 'id' => $id];
        if (!isset($this->subscriptions[$id])) {
            throw new NetSapiensException('not_found', 404);
        }
        unset($this->subscriptions[$id]);
        return [];
    }

    public function listPersonalContacts(string $domain, string $user): array
    {
        $this->calls[] = ['operation' => 'listPersonalContacts', 'id' => $domain . '/' . $user];
        if ($this->personalContactListFailure !== null) {
            throw $this->personalContactListFailure;
        }
        if ($this->contactListFailure !== null) {
            throw $this->contactListFailure;
        }
        $contacts = $this->personalContacts;
        $knownIds = [];
        foreach ($contacts as $contact) {
            $id = $contact['unique-id'] ?? $contact['unique_id'] ?? null;
            if (is_string($id) || is_numeric($id)) {
                $knownIds[trim((string) $id)] = true;
            }
        }
        foreach ($this->sharedContacts as $contact) {
            $id = $contact['unique-id'] ?? $contact['unique_id'] ?? null;
            $id = is_string($id) || is_numeric($id) ? trim((string) $id) : '';
            if ($id !== '' && isset($knownIds[$id])) {
                continue;
            }
            $tags = trim((string) ($contact['tags'] ?? ''));
            $tagTokens = preg_split('/\s*[,;|]+\s*/u', $tags, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (!in_array('shared_domain', array_map('strtolower', $tagTokens), true)) {
                $contact['tags'] = 'shared_domain,' . $tags;
            }
            $contacts[] = $contact;
            if ($id !== '') {
                $knownIds[$id] = true;
            }
        }
        return $contacts;
    }

    public function listSharedContacts(string $domain): array
    {
        $this->calls[] = ['operation' => 'listSharedContacts', 'id' => $domain];
        if ($this->sharedContactListFailure !== null) {
            throw $this->sharedContactListFailure;
        }
        if ($this->contactListFailure !== null) {
            throw $this->contactListFailure;
        }
        return $this->sharedContacts;
    }

    public function getPersonalContact(string $domain, string $user, string $contactId): array
    {
        $this->calls[] = ['operation' => 'getPersonalContact', 'id' => $contactId];
        foreach ($this->personalContacts as $contact) {
            if (($contact['unique-id'] ?? $contact['unique_id'] ?? null) === $contactId) {
                return $contact;
            }
        }
        throw new NetSapiensException('not_found', 404);
    }

    public function getSharedContact(string $domain, string $contactId): array
    {
        $this->calls[] = ['operation' => 'getSharedContact', 'id' => $contactId];
        foreach ($this->sharedContacts as $contact) {
            if (($contact['unique-id'] ?? $contact['unique_id'] ?? null) === $contactId) {
                return $contact;
            }
        }
        throw new NetSapiensException('not_found', 404);
    }

    public function createPersonalContact(string $domain, string $user, array $payload): array
    {
        $this->calls[] = ['operation' => 'createPersonalContact', 'payload' => $payload];
        $id = 'personal-' . (count($this->personalContacts) + 1);
        $contact = array_replace($payload, ['unique-id' => $id, 'created-datetime' => gmdate('Y-m-d\TH:i:s\Z')]);
        $this->personalContacts[] = $contact;
        return $this->omitCreatedContactId ? ['code' => 202, 'message' => 'Accepted'] : $contact;
    }

    public function updatePersonalContact(string $domain, string $user, string $contactId, array $payload): array
    {
        $this->calls[] = ['operation' => 'updatePersonalContact', 'id' => $contactId, 'payload' => $payload];
        foreach ($this->personalContacts as $index => $contact) {
            if (($contact['unique-id'] ?? $contact['unique_id'] ?? null) === $contactId) {
                $this->personalContacts[$index] = array_replace($contact, $payload);
                return $this->personalContacts[$index];
            }
        }
        throw new NetSapiensException('not_found', 404);
    }

    public function deletePersonalContact(string $domain, string $user, string $contactId): array
    {
        $this->calls[] = ['operation' => 'deletePersonalContact', 'id' => $contactId];
        foreach ($this->personalContacts as $index => $contact) {
            if (($contact['unique-id'] ?? $contact['unique_id'] ?? null) === $contactId) {
                array_splice($this->personalContacts, $index, 1);
                return [];
            }
        }
        throw new NetSapiensException('not_found', 404);
    }

    public function createSharedContact(string $domain, array $payload): array
    {
        $this->calls[] = ['operation' => 'createSharedContact', 'payload' => $payload];
        $id = 'shared-' . (count($this->sharedContacts) + 1);
        $contact = array_replace($payload, ['unique-id' => $id, 'created-datetime' => gmdate('Y-m-d\TH:i:s\Z')]);
        $this->sharedContacts[] = $contact;
        return $this->omitCreatedContactId ? ['code' => 202, 'message' => 'Accepted'] : $contact;
    }

    public function updateSharedContact(string $domain, string $contactId, array $payload): array
    {
        $this->calls[] = ['operation' => 'updateSharedContact', 'id' => $contactId, 'payload' => $payload];
        foreach ($this->sharedContacts as $index => $contact) {
            if (($contact['unique-id'] ?? $contact['unique_id'] ?? null) === $contactId) {
                $this->sharedContacts[$index] = array_replace($contact, $payload);
                return $this->sharedContacts[$index];
            }
        }
        throw new NetSapiensException('not_found', 404);
    }

    public function deleteSharedContact(string $domain, string $contactId): array
    {
        $this->calls[] = ['operation' => 'deleteSharedContact', 'id' => $contactId];
        foreach ($this->sharedContacts as $index => $contact) {
            if (($contact['unique-id'] ?? $contact['unique_id'] ?? null) === $contactId) {
                array_splice($this->sharedContacts, $index, 1);
                return [];
            }
        }
        throw new NetSapiensException('not_found', 404);
    }

    public function listMessageSessions(string $domain, string $user, int $limit = 100): array
    {
        $this->calls[] = ['operation' => 'listMessageSessions', 'limit' => $limit];
        return array_slice($this->messageSessions, 0, $limit);
    }

    public function listMessages(string $domain, string $user, string $sessionId, int $limit = 100, int $start = 1): array
    {
        $this->calls[] = ['operation' => 'listMessages', 'id' => $sessionId, 'limit' => $limit, 'start' => $start];
        return array_slice($this->messagesBySession[$sessionId] ?? [], max(0, $start - 1), $limit);
    }

    public function fetchProviderMedia(string $fileAccessUrl): ?array
    {
        $this->providerMediaCalls[] = $fileAccessUrl;
        return $this->providerMediaAssets[$fileAccessUrl] ?? null;
    }

    public function sendMessage(string $domain, string $user, ?string $sessionId, array $payload): array
    {
        $this->calls[] = ['operation' => 'sendMessage', 'id' => $sessionId ?? '', 'payload' => $payload];
        if ($this->sendOutcomes !== []) {
            $outcome = array_shift($this->sendOutcomes);
            if ($outcome instanceof NetSapiensException) {
                throw $outcome;
            }
            return $outcome;
        }
        return ['code' => 202, 'message' => 'Accepted'];
    }
}
