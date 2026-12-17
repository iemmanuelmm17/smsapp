<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use SmsApp\Config\SettingsRepository;
use SmsApp\NetSapiens\MessagingProviderInterface;
use SmsApp\NetSapiens\NetSapiensException;
use SmsApp\Support\Crypto;
use SmsApp\Support\HttpException;
use Throwable;

/** Owns the per-user remote subscription lifecycle and encrypted callback credentials. */
final class SubscriptionManager
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly Crypto $crypto,
        private readonly SettingsRepository $settings,
        private readonly MessagingProviderInterface $provider
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function listForOwner(int $ownerId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, external_id, model, subscription_domain, subscription_user, expires_at,
                    preferred_server, status, last_verified_at, created_at, updated_at, remote_status,
                    remote_error_count, remote_posts_count, current_active_server, last_reconciled_at
             FROM ns_subscriptions WHERE owner_user_id = :owner_user_id ORDER BY model'
        );
        $statement->execute([':owner_user_id' => $ownerId]);
        return $statement->fetchAll();
    }

    /** @return array<string, mixed> */
    public function create(int $ownerId, string $model, array $link): array
    {
        if (!in_array($model, ['message', 'messagesession'], true)) {
            throw new HttpException(422, 'invalid_subscription_model', 'Choose a supported event model.');
        }
        if ($ownerId < 1 || !$this->validIdentity((string) ($link['ns_user'] ?? ''), (string) ($link['ns_domain'] ?? ''))) {
            throw new HttpException(409, 'netsapiens_link_required', 'A valid NetSapiens user and domain link is required.');
        }
        $existing = $this->pdo->prepare('SELECT 1 FROM ns_subscriptions WHERE owner_user_id = :owner_user_id AND model = :model LIMIT 1');
        $existing->execute([':owner_user_id' => $ownerId, ':model' => $model]);
        if ($existing->fetchColumn() !== false) {
            throw new HttpException(409, 'subscription_exists', 'An event subscription already exists for this model.');
        }

        $publicUrl = $this->publicUrl();
        $secret = bin2hex(random_bytes(32));
        $callbackUrl = $publicUrl . '/webhooks/' . $secret;
        $settings = $this->settings->all();
        $reseller = trim((string) ($settings['netsapiens']['reseller'] ?? ''));
        $payload = [
            'model' => $model,
            'post-url' => $callbackUrl,
            'domain' => (string) $link['ns_domain'],
            'user' => (string) $link['ns_user'],
            'subscription-geo-support' => 'yes',
        ];
        if ($reseller !== '') {
            $payload['reseller'] = $reseller;
        }
        $this->applySubscriptionExpiry($payload, $settings);

        $remote = $this->resource($this->provider->createSubscription($payload));
        $externalId = $this->firstText($remote, ['id', 'subscription-id', 'subscription_id'], 255);
        if ($externalId === '' || preg_match('/^[A-Za-z0-9._@+-]{1,255}$/D', $externalId) !== 1) {
            throw new HttpException(502, 'subscription_create_failed', 'The event subscription could not be created.');
        }
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $expiresAt = $this->expiration($remote) ?? ($payload['subscription-expires-datetime'] ?? null);
        try {
            $insert = $this->pdo->prepare(
                'INSERT INTO ns_subscriptions (
                    external_id, model, subscription_domain, subscription_user, post_url_hash, expires_at,
                    preferred_server, status, last_verified_at, created_at, updated_at, owner_user_id,
                    callback_secret_hash, callback_secret_ciphertext, callback_url_ciphertext,
                    subscription_reseller, remote_status, remote_error_count, remote_posts_count, current_active_server
                 ) VALUES (
                    :external_id, :model, :subscription_domain, :subscription_user, :post_url_hash, :expires_at,
                    :preferred_server, :status, :last_verified_at, :created_at, :updated_at, :owner_user_id,
                    :callback_secret_hash, :callback_secret_ciphertext, :callback_url_ciphertext,
                    :subscription_reseller, :remote_status, :remote_error_count, :remote_posts_count, :current_active_server
                 )'
            );
            $insert->execute([
                ':external_id' => $externalId,
                ':model' => $model,
                ':subscription_domain' => (string) $link['ns_domain'],
                ':subscription_user' => (string) $link['ns_user'],
                ':post_url_hash' => hash('sha256', $callbackUrl),
                ':expires_at' => $expiresAt,
                ':preferred_server' => $this->firstText($remote, ['preferred-server', 'server_preferred'], 255) ?: null,
                ':status' => 'active',
                ':last_verified_at' => null,
                ':created_at' => $now,
                ':updated_at' => $now,
                ':owner_user_id' => $ownerId,
                ':callback_secret_hash' => hash('sha256', $secret),
                ':callback_secret_ciphertext' => $this->crypto->encrypt($secret),
                ':callback_url_ciphertext' => $this->crypto->encrypt($callbackUrl),
                ':subscription_reseller' => $reseller,
                ':remote_status' => $this->firstText($remote, ['status'], 80),
                ':remote_error_count' => $this->nonNegativeInt($remote['error-count'] ?? $remote['error_count'] ?? 0),
                ':remote_posts_count' => $this->nonNegativeInt($remote['posts-count'] ?? $remote['posts_count'] ?? 0),
                ':current_active_server' => $this->nullableText($this->firstText($remote, ['current-active-server', 'current_active_server'], 255)),
            ]);
        } catch (Throwable $exception) {
            try {
                $this->provider->deleteSubscription($externalId);
            } catch (Throwable) {
                // Preserve the original database failure; remote reconciliation can clean up an orphan.
            }
            throw $exception;
        }

        return $this->findOwned($ownerId, (int) $this->pdo->lastInsertId());
    }

    /** @return array<string, mixed> */
    public function verify(int $ownerId, int $localId): array
    {
        $local = $this->findOwned($ownerId, $localId);
        try {
            $remote = $this->resource($this->provider->getSubscription((string) $local['external_id']));
        } catch (NetSapiensException $exception) {
            if ($exception->httpStatus === 404) {
                $now = gmdate('Y-m-d\TH:i:s\Z');
                $update = $this->pdo->prepare(
                    'UPDATE ns_subscriptions SET status = \'missing\', remote_status = \'missing\', last_verified_at = :verified_at, updated_at = :updated_at
                     WHERE id = :id AND owner_user_id = :owner_user_id'
                );
                $update->execute([':verified_at' => $now, ':updated_at' => $now, ':id' => $localId, ':owner_user_id' => $ownerId]);
                return $this->findOwned($ownerId, $localId);
            }
            throw $exception;
        }

        $remoteUrl = $this->firstText($remote, ['post-url', 'post_url'], 2048);
        $expectedHash = (string) ($local['post_url_hash'] ?? '');
        $urlMatches = $remoteUrl !== '' && $expectedHash !== '' && hash_equals($expectedHash, hash('sha256', $remoteUrl));
        $remoteModel = $this->firstText($remote, ['model'], 80);
        $remoteDomain = $this->firstText($remote, ['domain'], 255);
        $remoteUser = $this->firstText($remote, ['user'], 255);
        $scopeMatches = ($remoteModel === '' || $remoteModel === (string) $local['model'])
            && ($remoteDomain === '' || strcasecmp($remoteDomain, (string) $local['subscription_domain']) === 0)
            && ($remoteUser === '' || strcasecmp($remoteUser, (string) $local['subscription_user']) === 0);
        $remoteStatus = $this->firstText($remote, ['status'], 80);
        $expiresAt = $this->expiration($remote) ?? ($local['expires_at'] ?? null);
        $expired = false;
        if ($expiresAt !== null) {
            try {
                $expired = (new DateTimeImmutable((string) $expiresAt, new DateTimeZone('UTC')))->getTimestamp() < time();
            } catch (\Throwable) {
                $expired = false;
            }
        }
        $status = !$urlMatches || !$scopeMatches ? 'error'
            : ($expired || strtolower($remoteStatus) === 'expired' ? 'expired'
                : (in_array(strtolower($remoteStatus), ['error', 'failed'], true) ? 'error' : 'active'));
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $update = $this->pdo->prepare(
            'UPDATE ns_subscriptions SET status = :status, expires_at = :expires_at, remote_status = :remote_status,
                remote_error_count = :remote_error_count, remote_posts_count = :remote_posts_count,
                preferred_server = :preferred_server, current_active_server = :current_active_server,
                last_verified_at = :last_verified_at, updated_at = :updated_at
             WHERE id = :id AND owner_user_id = :owner_user_id'
        );
        $update->execute([
            ':status' => $status,
            ':expires_at' => $expiresAt,
            ':remote_status' => $remoteStatus,
            ':remote_error_count' => $this->nonNegativeInt($remote['error-count'] ?? $remote['error_count'] ?? 0),
            ':remote_posts_count' => $this->nonNegativeInt($remote['posts-count'] ?? $remote['posts_count'] ?? 0),
            ':preferred_server' => $this->nullableText($this->firstText($remote, ['preferred-server', 'server_preferred'], 255)),
            ':current_active_server' => $this->nullableText($this->firstText($remote, ['current-active-server', 'current_active_server'], 255)),
            ':last_verified_at' => $now,
            ':updated_at' => $now,
            ':id' => $localId,
            ':owner_user_id' => $ownerId,
        ]);
        return $this->findOwned($ownerId, $localId);
    }

    /** @return array<string, mixed> */
    public function update(int $ownerId, int $localId, string $preferredServer): array
    {
        $local = $this->findOwned($ownerId, $localId);
        $preferredServer = trim($preferredServer);
        if ($preferredServer !== '' && !$this->validServerName($preferredServer)) {
            throw new HttpException(422, 'invalid_preferred_server', 'Enter a valid preferred server hostname or IP address.');
        }
        $secretCiphertext = (string) ($local['callback_secret_ciphertext'] ?? '');
        if ($secretCiphertext === '') {
            throw new HttpException(409, 'subscription_secret_missing', 'The event subscription must be recreated before it can be updated.');
        }
        $secret = $this->crypto->decrypt($secretCiphertext);
        $callbackUrl = $this->publicUrl() . '/webhooks/' . $secret;
        $payload = [
            'model' => (string) $local['model'],
            'post-url' => $callbackUrl,
            'domain' => (string) $local['subscription_domain'],
            'user' => (string) $local['subscription_user'],
            'subscription-geo-support' => 'yes',
            'preferred-server' => $preferredServer,
        ];
        if ((string) ($local['subscription_reseller'] ?? '') !== '') {
            $payload['reseller'] = (string) $local['subscription_reseller'];
        }
        $this->applySubscriptionExpiry($payload, $this->settings->all());
        $remote = $this->resource($this->provider->updateSubscription((string) $local['external_id'], $payload));
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $expiresAt = $this->expiration($remote) ?? ($payload['subscription-expires-datetime'] ?? ($local['expires_at'] ?? null));
        $update = $this->pdo->prepare(
            'UPDATE ns_subscriptions SET post_url_hash = :post_url_hash, callback_url_ciphertext = :callback_url_ciphertext,
                expires_at = :expires_at, preferred_server = :preferred_server, remote_status = :remote_status,
                remote_error_count = :remote_error_count, remote_posts_count = :remote_posts_count,
                current_active_server = :current_active_server, status = \'active\', updated_at = :updated_at
             WHERE id = :id AND owner_user_id = :owner_user_id'
        );
        $update->execute([
            ':post_url_hash' => hash('sha256', $callbackUrl),
            ':callback_url_ciphertext' => $this->crypto->encrypt($callbackUrl),
            ':expires_at' => $expiresAt,
            ':preferred_server' => $preferredServer === '' ? null : $preferredServer,
            ':remote_status' => $this->firstText($remote, ['status'], 80)
                ?: (string) ($local['remote_status'] ?? ''),
            ':remote_error_count' => $this->nonNegativeInt($remote['error-count'] ?? $remote['error_count'] ?? $local['remote_error_count'] ?? 0),
            ':remote_posts_count' => $this->nonNegativeInt($remote['posts-count'] ?? $remote['posts_count'] ?? $local['remote_posts_count'] ?? 0),
            ':current_active_server' => $this->nullableText($this->firstText($remote, ['current-active-server', 'current_active_server'], 255))
                ?? ($local['current_active_server'] ?? null),
            ':updated_at' => $now,
            ':id' => $localId,
            ':owner_user_id' => $ownerId,
        ]);
        return $this->findOwned($ownerId, $localId);
    }

    public function delete(int $ownerId, int $localId): void
    {
        $local = $this->findOwned($ownerId, $localId);
        try {
            $this->provider->deleteSubscription((string) $local['external_id']);
        } catch (NetSapiensException $exception) {
            if ($exception->httpStatus !== 404) {
                throw $exception;
            }
        }
        $delete = $this->pdo->prepare('DELETE FROM ns_subscriptions WHERE id = :id AND owner_user_id = :owner_user_id');
        $delete->execute([':id' => $localId, ':owner_user_id' => $ownerId]);
    }

    private function findOwned(int $ownerId, int $localId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM ns_subscriptions WHERE id = :id AND owner_user_id = :owner_user_id LIMIT 1');
        $statement->execute([':id' => $localId, ':owner_user_id' => $ownerId]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            throw new HttpException(404, 'subscription_not_found', 'The event subscription could not be found.');
        }
        return $row;
    }

    private function applySubscriptionExpiry(array &$payload, array $settings): void
    {
        if (($settings['netsapiens']['auth_mode'] ?? 'api_key') === 'oauth') {
            // NetSapiens otherwise ties a subscription's lifetime to a short-lived OAuth token.
            $payload['subscription-expires-datetime'] = gmdate('Y-m-d H:i:s', time() + 365 * 24 * 60 * 60);
        }
    }

    private function publicUrl(): string
    {
        $settings = $this->settings->all();
        $publicUrl = rtrim((string) ($settings['app']['public_url'] ?? ''), '/');
        if ($publicUrl === '') {
            throw new HttpException(409, 'public_url_required', 'Set the canonical public HTTP or HTTPS app URL before creating a webhook subscription.');
        }
        return $publicUrl;
    }

    private function validIdentity(string $user, string $domain): bool
    {
        return preg_match('/^[A-Za-z0-9._+-]{1,255}$/D', $user) === 1
            && preg_match('/^[A-Za-z0-9.-]{1,255}$/D', $domain) === 1;
    }

    private function validServerName(string $server): bool
    {
        if (strlen($server) > 255 || preg_match('/[\x00-\x20\x7F\/\\?#]/', $server)) {
            return false;
        }
        $host = trim($server, '[]');
        return filter_var($host, FILTER_VALIDATE_IP) !== false
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    /** @param array<string|int, mixed> $response @return array<string|int, mixed> */
    private function resource(array $response): array
    {
        foreach (['subscription', 'data'] as $key) {
            if (isset($response[$key]) && is_array($response[$key])) {
                return $response[$key];
            }
        }
        return $response;
    }

    private function firstText(array $values, array $keys, int $maximum): string
    {
        foreach ($keys as $key) {
            if (isset($values[$key]) && is_scalar($values[$key])) {
                return substr(trim((string) $values[$key]), 0, $maximum);
            }
        }
        return '';
    }

    private function expiration(array $remote): ?string
    {
        $value = $this->firstText($remote, ['subscription-expires-datetime', 'expires_at', 'expires-at'], 64);
        return $value === '' ? null : $value;
    }

    private function nonNegativeInt(mixed $value): int
    {
        $validated = is_scalar($value) ? filter_var((string) $value, FILTER_VALIDATE_INT) : false;
        return $validated === false ? 0 : max(0, min(2_147_483_647, (int) $validated));
    }

    private function nullableText(string $value): ?string
    {
        return $value === '' ? null : $value;
    }
}
