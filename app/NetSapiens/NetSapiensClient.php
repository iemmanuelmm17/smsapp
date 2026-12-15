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

final class NetSapiensClient implements MessagingProviderInterface
{
    private const MAX_ATTEMPTS = 3;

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

    private function requestJson(string $method, string $endpoint, ?array $payload, bool $authenticated): array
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

            $response = $this->sendWithRetries($method, $endpoint, $headers, $body, $config);
            if ($response->status === 401 && $authenticated && $authMode === 'oauth' && !$refreshedAfter401) {
                $this->refreshAfterUnauthorized();
                $refreshedAfter401 = true;
                continue;
            }
            return $this->decodeResponse($response);
        }
        throw new NetSapiensException('unauthorized');
    }

    private function sendWithRetries(string $method, string $endpoint, array $headers, ?string $body, array $config): HttpResponse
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
                if ($attempt + 1 < self::MAX_ATTEMPTS) {
                    $this->backoff($attempt);
                    continue;
                }
                throw new NetSapiensException('transport_error', null, true);
            } catch (NetSapiensException $exception) {
                throw $exception;
            } catch (Throwable) {
                if ($attempt + 1 < self::MAX_ATTEMPTS) {
                    $this->backoff($attempt);
                    continue;
                }
                throw new NetSapiensException('transport_error', null, true);
            }

            if (($response->status === 429 || $response->status >= 500) && $attempt + 1 < self::MAX_ATTEMPTS) {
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

    private function recordFailure(string $event, Throwable $exception): void
    {
        $context = ['reference_id' => RequestContext::referenceId(), 'exception' => get_class($exception)];
        if ($exception instanceof NetSapiensException) {
            $context['error_code'] = $exception->errorCode;
            $context['http_status'] = $exception->httpStatus;
        } elseif ($exception instanceof TransportException) {
            $context['error_code'] = $exception->transportCode;
        }
        $this->logger->warning($event, $context);
    }
}
