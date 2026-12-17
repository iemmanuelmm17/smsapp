<?php
declare(strict_types=1);

namespace SmsApp\NetSapiens;

use JsonException;
use SmsApp\Config\SettingsRepository;
use SmsApp\NetSapiens\DTO\ApiVersion;
use SmsApp\NetSapiens\DTO\ConnectionTestResult;
use SmsApp\NetSapiens\DTO\HttpResponse;
use SmsApp\NetSapiens\DTO\TokenData;
use SmsApp\NetSapiens\DTO\TokenTestResult;
use SmsApp\NetSapiens\Transport\HttpTransportInterface;
use SmsApp\NetSapiens\Transport\TransportException;
use SmsApp\Support\Logger;
use SmsApp\Support\RequestContext;
use Throwable;

final class NetSapiensClient implements MessagingProviderInterface, ProviderMediaFetcherInterface
{
    private const MAX_ATTEMPTS = 3;
    private const MAX_PROVIDER_MEDIA_BYTES = 10_485_760;

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly HttpTransportInterface $transport,
        private readonly TokenCacheInterface $tokenCache,
        private readonly RateLimiterInterface $rateLimiter,
        private readonly Logger $logger
    ) {
    }

    public function fetchApiVersion(): ApiVersion
    {
        $data = $this->requestJson('GET', '/version', null, true);
        if (!isset($data['apiversion'], $data['hostname'])
            || !is_string($data['apiversion'])
            || !is_string($data['hostname'])) {
            throw new NetSapiensException('invalid_version_response');
        }
        return new ApiVersion($data['apiversion'], $data['hostname']);
    }

    public function testConnection(): ConnectionTestResult
    {
        $started = microtime(true);
        try {
            $this->fetchApiVersion();
            return new ConnectionTestResult(
                true,
                'Connection verified. The configured NetSapiens API responded successfully.',
                (int) round((microtime(true) - $started) * 1000)
            );
        } catch (Throwable $exception) {
            $this->recordFailure('connection_test_failed', $exception);
            return new ConnectionTestResult(
                false,
                'Connection failed. Check the saved server URL, authentication settings, network access, and TLS settings.',
                (int) round((microtime(true) - $started) * 1000)
            );
        }
    }

    /** @return array<string|int, mixed> */
    public function listSubscriptions(int $start = 1, int $limit = 100): array
    {
        $start = max(1, min(1_000_000, $start));
        $limit = max(1, min(1000, $limit));
        return $this->requestJson('GET', '/subscriptions?' . http_build_query([
            'start' => $start,
            'limit' => $limit,
        ], '', '&', PHP_QUERY_RFC3986), null, true);
    }

    /** @param array<string, mixed> $payload @return array<string|int, mixed> */
    public function createSubscription(array $payload): array
    {
        return $this->requestJson('POST', '/subscriptions', $payload, true);
    }

    /** @return array<string|int, mixed> */
    public function getSubscription(string $id): array
    {
        return $this->requestJson('GET', '/subscriptions/' . $this->resourceSegment($id), null, true);
    }

    /** @param array<string, mixed> $payload @return array<string|int, mixed> */
    public function updateSubscription(string $id, array $payload): array
    {
        return $this->requestJson('PUT', '/subscriptions/' . $this->resourceSegment($id), $payload, true);
    }

    /** @return array<string|int, mixed> */
    public function deleteSubscription(string $id): array
    {
        return $this->requestJson('DELETE', '/subscriptions/' . $this->resourceSegment($id), null, true);
    }

    /**
     * Fetches the linked user's contact list; domain-shared rows are marked by `shared_domain`.
     * @return array<string|int, mixed>
     */
    public function listPersonalContacts(string $domain, string $user): array
    {
        $endpoint = '/domains/' . $this->resourceSegment($domain)
            . '/users/' . $this->resourceSegment($user) . '/contacts';
        return $this->requestJson('GET', $endpoint, null, true);
    }

    /** @return array<string|int, mixed> */
    public function listSharedContacts(string $domain): array
    {
        return $this->requestJson(
            'GET',
            '/domains/' . $this->resourceSegment($domain) . '/contacts',
            null,
            true
        );
    }

    /** @return array<string|int, mixed> */
    public function getPersonalContact(string $domain, string $user, string $contactId): array
    {
        $endpoint = '/domains/' . $this->resourceSegment($domain)
            . '/users/' . $this->resourceSegment($user)
            . '/contacts/' . $this->resourceSegment($contactId);
        return $this->requestJson('GET', $endpoint, null, true);
    }

    /** @return array<string|int, mixed> */
    public function getSharedContact(string $domain, string $contactId): array
    {
        $endpoint = '/domains/' . $this->resourceSegment($domain)
            . '/contacts/' . $this->resourceSegment($contactId);
        return $this->requestJson('GET', $endpoint, null, true);
    }

    /** @param array<string, string> $payload @return array<string|int, mixed> */
    public function createPersonalContact(string $domain, string $user, array $payload): array
    {
        $endpoint = '/domains/' . $this->resourceSegment($domain)
            . '/users/' . $this->resourceSegment($user) . '/contacts';
        // The v44.4 POST is not documented as idempotent. Do not replay an ambiguous write.
        return $this->requestJson('POST', $endpoint, $this->contactPayload($payload, false), true, false);
    }

    /** @param array<string, string> $payload @return array<string|int, mixed> */
    public function updatePersonalContact(string $domain, string $user, string $contactId, array $payload): array
    {
        $endpoint = '/domains/' . $this->resourceSegment($domain)
            . '/users/' . $this->resourceSegment($user)
            . '/contacts/' . $this->resourceSegment($contactId);
        return $this->requestJson('PUT', $endpoint, $this->contactPayload($payload, true), true);
    }

    /** @return array<string|int, mixed> */
    public function deletePersonalContact(string $domain, string $user, string $contactId): array
    {
        $endpoint = '/domains/' . $this->resourceSegment($domain)
            . '/users/' . $this->resourceSegment($user)
            . '/contacts/' . $this->resourceSegment($contactId);
        return $this->requestJson('DELETE', $endpoint, null, true);
    }

    /** @param array<string, string> $payload @return array<string|int, mixed> */
    public function createSharedContact(string $domain, array $payload): array
    {
        $endpoint = '/domains/' . $this->resourceSegment($domain) . '/contacts';
        // The v44.4 POST is not documented as idempotent. Do not replay an ambiguous write.
        return $this->requestJson('POST', $endpoint, $this->contactPayload($payload, false), true, false);
    }

    /** @param array<string, string> $payload @return array<string|int, mixed> */
    public function updateSharedContact(string $domain, string $contactId, array $payload): array
    {
        $endpoint = '/domains/' . $this->resourceSegment($domain)
            . '/contacts/' . $this->resourceSegment($contactId);
        return $this->requestJson('PUT', $endpoint, $this->contactPayload($payload, false), true);
    }

    /** @return array<string|int, mixed> */
    public function deleteSharedContact(string $domain, string $contactId): array
    {
        $endpoint = '/domains/' . $this->resourceSegment($domain)
            . '/contacts/' . $this->resourceSegment($contactId);
        return $this->requestJson('DELETE', $endpoint, null, true);
    }

    /** @param array<string, string> $payload @return array<string, string> */
    private function contactPayload(array $payload, bool $personalUpdate): array
    {
        $fields = [
            'name-first-name',
            'name-middle-name',
            'name-last-name',
            'email',
            'company',
            'phonenumber-work',
            'phonenumber-cell',
            'phonenumber-fax',
            'phonenumber-home',
        ];
        if ($personalUpdate) {
            $fields[] = 'created-datetime';
        }
        $normalized = [];
        foreach ($fields as $field) {
            if (!array_key_exists($field, $payload) || !is_string($payload[$field])) {
                throw new NetSapiensException('invalid_contact_payload');
            }
            $normalized[$field] = $payload[$field];
        }
        return $normalized;
    }

    /** @return array<string|int, mixed> */
    public function listMessageSessions(string $domain, string $user, int $limit = 100): array
    {
        $limit = max(1, min(1000, $limit));
        $endpoint = '/domains/' . $this->resourceSegment($domain)
            . '/users/' . $this->resourceSegment($user) . '/messagesessions?'
            . http_build_query(['limit' => $limit], '', '&', PHP_QUERY_RFC3986);
        return $this->requestJson('GET', $endpoint, null, true);
    }

    /** @return array<string|int, mixed> */
    public function listMessages(string $domain, string $user, string $sessionId, int $limit = 100, int $start = 1): array
    {
        $limit = max(1, min(1000, $limit));
        $start = max(1, min(1_000_000, $start));
        $query = ['limit' => $limit];
        if ($start > 1) {
            $query['start'] = $start;
        }
        $endpoint = '/domains/' . $this->resourceSegment($domain)
            . '/users/' . $this->resourceSegment($user)
            . '/messagesessions/' . $this->resourceSegment($sessionId) . '/messages?'
            . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        return $this->requestJson('GET', $endpoint, null, true);
    }

    /** @param array<string, mixed> $payload @return array<string|int, mixed> */
    public function sendMessage(string $domain, string $user, ?string $sessionId, array $payload): array
    {
        $base = '/domains/' . $this->resourceSegment($domain)
            . '/users/' . $this->resourceSegment($user);
        $endpoint = $base . '/messages';
        if ($sessionId !== null) {
            if ($sessionId === '' || strlen($sessionId) > 255 || preg_match('/^[A-Za-z0-9._@+-]+$/D', $sessionId) !== 1) {
                throw new NetSapiensException('invalid_messagesession_identifier');
            }
            $endpoint = $base . '/messagesessions/' . rawurlencode($sessionId) . '/messages';
        }

        // The documented send endpoints are POSTs with no provider idempotency key.
        // Never automatically replay a timed-out or transiently rejected send: the first
        // request may already have been accepted. The worker records ambiguous outcomes.
        try {
            return $this->requestJson('POST', $endpoint, $payload, true, false);
        } catch (Throwable $exception) {
            $messageKind = strtolower((string) ($payload['type'] ?? ''));
            $this->recordFailure(
                'message_send_failed',
                $exception,
                ['media_kind' => in_array($messageKind, ['sms', 'mms'], true) ? $messageKind : 'unknown']
            );
            throw $exception;
        }
    }

    /**
     * Copy an image from the configured provider origin or an explicitly trusted
     * media hostname. Cross-origin hosts receive no provider Authorization header;
     * provider-issued file-access URLs are used as-is. Redirects are disabled and responses
     * are byte-bounded. The URL is never exposed to the browser or logged.
     * @return array{mime_type: string, bytes: string}|null
     */
    public function fetchProviderMedia(string $fileAccessUrl): ?array
    {
        try {
            $config = $this->nsConfig();
            $accessMode = $this->providerMediaAccessMode(
                $fileAccessUrl,
                (string) ($config['base_url'] ?? ''),
                $config['media_hosts'] ?? []
            );
            if (!filter_var($config['verify_tls'] ?? true, FILTER_VALIDATE_BOOL) || $accessMode === null) {
                return null;
            }
            $headers = ['Accept: image/jpeg, image/png, image/webp'];
            if ($accessMode === 'same_origin') {
                $headers[] = 'Authorization: Bearer ' . $this->bearerToken((string) ($config['auth_mode'] ?? 'api_key'));
            }
            $response = $this->transport->send(
                'GET',
                $fileAccessUrl,
                $headers,
                null,
                max(1, min(8, (int) ($config['request_timeout'] ?? 8))),
                max(1, min(3, (int) ($config['connect_timeout'] ?? 3))),
                true,
                self::MAX_PROVIDER_MEDIA_BYTES
            );
        } catch (Throwable) {
            return null;
        }

        $mimeType = strtolower(trim(explode(';', (string) ($response->header('content-type') ?? ''), 2)[0]));
        if ($response->status !== 200 || $response->body === ''
            || strlen($response->body) > self::MAX_PROVIDER_MEDIA_BYTES
            || !in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            return null;
        }
        return ['mime_type' => $mimeType, 'bytes' => $response->body];
    }

    /** @param mixed $trustedMediaHosts */
    private function providerMediaAccessMode(string $url, string $baseUrl, mixed $trustedMediaHosts): ?string
    {
        if ($url === '' || strlen($url) > 4096 || preg_match('/[\x00-\x20\x7f]/', $url) === 1 || str_contains($url, chr(92))) {
            return null;
        }
        $target = parse_url($url);
        if (!is_array($target) || strtolower((string) ($target['scheme'] ?? '')) !== 'https'
            || !isset($target['host']) || isset($target['user']) || isset($target['pass']) || isset($target['fragment'])) {
            return null;
        }
        $targetHost = strtolower(rtrim((string) $target['host'], '.'));
        $targetPort = isset($target['port']) ? (int) $target['port'] : 443;
        if ($targetHost === '' || $targetPort < 1 || $targetPort > 65535) {
            return null;
        }

        $base = parse_url($baseUrl);
        if (is_array($base) && strtolower((string) ($base['scheme'] ?? '')) === 'https'
            && isset($base['host']) && !isset($base['user']) && !isset($base['pass'])
            && !isset($base['query']) && !isset($base['fragment'])) {
            $baseHost = strtolower(rtrim((string) $base['host'], '.'));
            $basePort = isset($base['port']) ? (int) $base['port'] : 443;
            if ($baseHost !== '' && $basePort >= 1 && $basePort <= 65535
                && hash_equals($baseHost, $targetHost) && $basePort === $targetPort) {
                return 'same_origin';
            }
        }

        if ($targetPort !== 443 || !is_array($trustedMediaHosts)) {
            return null;
        }
        foreach ($trustedMediaHosts as $trustedHost) {
            if (!is_string($trustedHost) || $trustedHost === '' || strlen($trustedHost) > 253
                || filter_var($trustedHost, FILTER_VALIDATE_IP) !== false
                || filter_var($trustedHost, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
                continue;
            }
            $trustedHost = strtolower(rtrim($trustedHost, '.'));
            if ($trustedHost !== '' && hash_equals($trustedHost, $targetHost)) {
                return 'trusted_media_host';
            }
        }
        return null;
    }

    private function resourceSegment(string $value): string
    {
        if ($value === '' || strlen($value) > 255 || preg_match('/^[A-Za-z0-9._@+-]+$/D', $value) !== 1) {
            throw new NetSapiensException('invalid_resource_identifier');
        }
        return rawurlencode($value);
    }

    public function testToken(): TokenTestResult
    {
        try {
            $config = $this->nsConfig();
            if (($config['auth_mode'] ?? '') === 'api_key') {
                $data = $this->requestJson('GET', '/apikeys/~', null, true);
                if (!isset($data['key-id']) || !is_string($data['key-id'])) {
                    throw new NetSapiensException('invalid_api_key_response');
                }
                return new TokenTestResult(true, 'The configured API key was accepted.');
            }

            $token = $this->getAccessToken(true);
            return new TokenTestResult(
                true,
                'A service access token was issued successfully.',
                gmdate('Y-m-d\TH:i:s\Z', $token->expiresAt)
            );
        } catch (Throwable $exception) {
            $this->recordFailure('token_test_failed', $exception);
            return new TokenTestResult(false, 'Authentication failed. Check the saved credentials and access scope.');
        }
    }

    private function requestJson(string $method, string $endpoint, ?array $payload, bool $authenticated, bool $retryTransient = true): array
    {
        $config = $this->nsConfig();
        $authMode = (string) ($config['auth_mode'] ?? 'api_key');
        $refreshedAfter401 = false;

        for ($requestAttempt = 0; $requestAttempt < 2; $requestAttempt++) {
            $headers = ['Accept: application/json'];
            $body = null;
            if ($payload !== null) {
                try {
                    $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    throw new NetSapiensException('request_encoding_failed');
                }
                $headers[] = 'Content-Type: application/json';
            }
            if ($authenticated) {
                $bearer = $this->bearerToken($authMode);
                $headers[] = 'Authorization: Bearer ' . $bearer;
            }

            $response = $this->sendWithRetries($method, $endpoint, $headers, $body, $config, $retryTransient);
            if ($response->status === 401 && $authenticated && $authMode === 'oauth' && !$refreshedAfter401) {
                $this->refreshAfterUnauthorized();
                $refreshedAfter401 = true;
                continue;
            }
            return $this->decodeResponse($response);
        }
        throw new NetSapiensException('unauthorized');
    }

    private function sendWithRetries(string $method, string $endpoint, array $headers, ?string $body, array $config, bool $retryTransient = true): HttpResponse
    {
        $url = $this->buildUrl($endpoint, $config);
        $timeout = (int) ($config['request_timeout'] ?? 20);
        $connectTimeout = (int) ($config['connect_timeout'] ?? 5);
        $rate = (int) ($config['rate_limit_per_minute'] ?? 60);

        for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++) {
            try {
                $this->rateLimiter->waitForSlot($rate);
                $response = $this->transport->send(
                    $method,
                    $url,
                    $headers,
                    $body,
                    $timeout,
                    $connectTimeout,
                    (bool) ($config['verify_tls'] ?? true)
                );
            } catch (TransportException $exception) {
                if ($retryTransient && $attempt + 1 < self::MAX_ATTEMPTS) {
                    $this->backoff($attempt);
                    continue;
                }
                throw new NetSapiensException('transport_error', null, true);
            } catch (NetSapiensException $exception) {
                throw $exception;
            } catch (Throwable) {
                if ($retryTransient && $attempt + 1 < self::MAX_ATTEMPTS) {
                    $this->backoff($attempt);
                    continue;
                }
                throw new NetSapiensException('transport_error', null, true);
            }

            if ($retryTransient && ($response->status === 429 || $response->status >= 500) && $attempt + 1 < self::MAX_ATTEMPTS) {
                $this->backoff($attempt, $response->header('retry-after'));
                continue;
            }
            return $response;
        }
        throw new NetSapiensException('transport_error', null, true);
    }

    private function decodeResponse(HttpResponse $response): array
    {
        if ($response->status < 200 || $response->status >= 300) {
            throw new NetSapiensException(
                $response->status === 401 ? 'unauthorized' : ($response->status === 429 ? 'rate_limited' : 'provider_error'),
                $response->status,
                $response->status === 429 || $response->status >= 500
            );
        }
        if ($response->body === '') {
            return [];
        }
        try {
            $decoded = json_decode($response->body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new NetSapiensException('invalid_json_response', $response->status);
        }
        if (!is_array($decoded)) {
            throw new NetSapiensException('invalid_json_response', $response->status);
        }
        return $decoded;
    }

    private function bearerToken(string $authMode): string
    {
        $config = $this->nsConfig();
        if ($authMode === 'api_key') {
            $key = (string) ($config['api_key'] ?? '');
            if ($key === '') {
                throw new NetSapiensException('missing_api_key');
            }
            return $key;
        }
        return $this->getAccessToken(false)->accessToken;
    }

    private function getAccessToken(bool $forceRefresh): TokenData
    {
        $config = $this->nsConfig();
        if (($config['auth_mode'] ?? '') !== 'oauth') {
            throw new NetSapiensException('oauth_not_enabled');
        }
        $cached = $this->tokenCache->get();
        if (!$forceRefresh && $cached !== null && $cached->expiresAt > time() + 60) {
            return $cached;
        }

        if ($cached !== null && $cached->refreshToken !== null && $cached->refreshToken !== '') {
            try {
                $refreshed = $this->requestToken([
                    'grant_type' => 'refresh_token',
                    'client_id' => (string) ($config['client_id'] ?? ''),
                    'client_secret' => (string) ($config['client_secret'] ?? ''),
                    'refresh_token' => $cached->refreshToken,
                ], $cached->refreshToken);
                $this->tokenCache->put($refreshed);
                return $refreshed;
            } catch (NetSapiensException $exception) {
                $this->logger->warning('netsapiens_token_refresh_failed', ['error_code' => $exception->errorCode]);
                $this->tokenCache->clear();
            }
        }

        $username = (string) ($config['username'] ?? '');
        $password = (string) ($config['password'] ?? '');
        $clientId = (string) ($config['client_id'] ?? '');
        $clientSecret = (string) ($config['client_secret'] ?? '');
        if ($username === '' || $password === '' || $clientId === '' || $clientSecret === '') {
            throw new NetSapiensException('missing_oauth_credentials');
        }
        $token = $this->requestToken([
            'grant_type' => 'password',
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'username' => $username,
            'password' => $password,
        ], null);
        $this->tokenCache->put($token);
        return $token;
    }

    private function refreshAfterUnauthorized(): void
    {
        $cached = $this->tokenCache->get();
        if ($cached === null) {
            $this->tokenCache->clear();
            $this->getAccessToken(true);
            return;
        }
        if ($cached->refreshToken === null || $cached->refreshToken === '') {
            $this->tokenCache->clear();
            $this->getAccessToken(true);
            return;
        }

        $config = $this->nsConfig();
        try {
            $token = $this->requestToken([
                'grant_type' => 'refresh_token',
                'client_id' => (string) ($config['client_id'] ?? ''),
                'client_secret' => (string) ($config['client_secret'] ?? ''),
                'refresh_token' => $cached->refreshToken,
            ], $cached->refreshToken);
            $this->tokenCache->put($token);
        } catch (NetSapiensException) {
            $this->tokenCache->clear();
            $this->getAccessToken(true);
        }
    }

    private function requestToken(array $payload, ?string $previousRefreshToken): TokenData
    {
        $config = $this->nsConfig();
        $headers = ['Accept: application/json', 'Content-Type: application/json'];
        try {
            $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new NetSapiensException('request_encoding_failed');
        }
        $response = $this->sendWithRetries('POST', '/tokens', $headers, $body, $config);
        $data = $this->decodeResponse($response);
        if (!isset($data['access_token'], $data['expires_in'])
            || !is_string($data['access_token'])
            || $data['access_token'] === ''
            || !is_numeric($data['expires_in'])) {
            throw new NetSapiensException('invalid_token_response', $response->status);
        }
        $expiresIn = (int) $data['expires_in'];
        if ($expiresIn < 1) {
            throw new NetSapiensException('invalid_token_response', $response->status);
        }
        $refreshToken = isset($data['refresh_token']) && is_string($data['refresh_token']) && $data['refresh_token'] !== ''
            ? $data['refresh_token']
            : $previousRefreshToken;
        return new TokenData($data['access_token'], $refreshToken, time() + $expiresIn);
    }

    private function buildUrl(string $endpoint, array $config): string
    {
        $baseUrl = rtrim((string) ($config['base_url'] ?? ''), '/');
        $apiPath = trim((string) ($config['api_version_path'] ?? ''), '/');
        if ($baseUrl === '' || $apiPath === '') {
            throw new NetSapiensException('service_url_not_configured');
        }
        $parts = parse_url($baseUrl);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower((string) $parts['scheme']), ['https', 'http'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new NetSapiensException('service_url_invalid');
        }
        return $baseUrl . '/' . $apiPath . '/' . ltrim($endpoint, '/');
    }

    private function nsConfig(): array
    {
        $settings = $this->settings->all();
        $config = $settings['netsapiens'] ?? null;
        if (!is_array($config)) {
            throw new NetSapiensException('service_settings_invalid');
        }
        return $config;
    }

    private function backoff(int $attempt, ?string $retryAfter = null): void
    {
        $delayMilliseconds = 250 * (2 ** $attempt) + random_int(0, 150);
        if ($retryAfter !== null && $retryAfter !== '') {
            if (ctype_digit($retryAfter)) {
                $delayMilliseconds = max($delayMilliseconds, min(30_000, (int) $retryAfter * 1000));
            } else {
                $retryAt = strtotime($retryAfter);
                if ($retryAt !== false) {
                    $delayMilliseconds = max($delayMilliseconds, min(30_000, max(0, $retryAt - time()) * 1000));
                }
            }
        }
        usleep($delayMilliseconds * 1000);
    }

    private function recordFailure(string $event, Throwable $exception, array $safeContext = []): void
    {
        $context = array_merge(
            ['reference_id' => RequestContext::referenceId(), 'exception' => get_class($exception)],
            $safeContext
        );
        if ($exception instanceof NetSapiensException) {
            $context['error_code'] = $exception->errorCode;
            $context['http_status'] = $exception->httpStatus;
        } elseif ($exception instanceof TransportException) {
            $context['error_code'] = $exception->transportCode;
        }
        $this->logger->warning($event, $context);
    }
}
