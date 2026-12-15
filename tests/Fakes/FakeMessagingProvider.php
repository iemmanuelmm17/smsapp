<?php
declare(strict_types=1);

namespace SmsApp\Tests\Fakes;

use SmsApp\NetSapiens\DTO\ApiVersion;
use SmsApp\NetSapiens\DTO\ConnectionTestResult;
use SmsApp\NetSapiens\DTO\TokenTestResult;
use SmsApp\NetSapiens\MessagingProviderInterface;
use SmsApp\NetSapiens\NetSapiensException;

final class FakeMessagingProvider implements MessagingProviderInterface
{
    /** @var array<string, array<string, mixed>> */
    public array $subscriptions = [];
    public bool $omitCreatedSubscriptionExpiry = false;
    /** @var list<array<string, mixed>> */
    public array $messageSessions = [];
    /** @var array<string, list<array<string, mixed>>> */
    public array $messagesBySession = [];
    /** @var list<array{operation: string, id?: string, payload?: array}> */
    public array $calls = [];
    /** @var list<array<string, mixed>|NetSapiensException> */
    public array $sendOutcomes = [];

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

    public function listMessageSessions(string $domain, string $user, int $limit = 100): array
    {
        $this->calls[] = ['operation' => 'listMessageSessions'];
        return array_slice($this->messageSessions, 0, $limit);
    }

    public function listMessages(string $domain, string $user, string $sessionId, int $limit = 100): array
    {
        $this->calls[] = ['operation' => 'listMessages', 'id' => $sessionId];
        return array_slice($this->messagesBySession[$sessionId] ?? [], 0, $limit);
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
