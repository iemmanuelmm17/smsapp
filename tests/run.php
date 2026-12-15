<?php
declare(strict_types=1);

use SmsApp\Config\SettingsRepository;
use SmsApp\Config\SettingsValidator;
use SmsApp\Database\Migrator;
use SmsApp\Database\SqliteRateLimiter;
use SmsApp\Database\SqliteTokenCache;
use SmsApp\Http\Request;
use SmsApp\Http\Response;
use SmsApp\Http\Router;
use SmsApp\NetSapiens\DTO\HttpResponse;
use SmsApp\NetSapiens\DTO\TokenData;
use SmsApp\NetSapiens\NetSapiensClient;
use SmsApp\Security\Csrf;
use SmsApp\Security\LoginThrottle;
use SmsApp\Security\PasswordHasher;
use SmsApp\Support\Crypto;
use SmsApp\Support\Logger;
use SmsApp\Support\Paths;
use SmsApp\Tests\Fakes\FakeHttpTransport;
use SmsApp\Tests\Fakes\MemoryTokenCache;
use SmsApp\Tests\Fakes\NoopRateLimiter;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require __DIR__ . DIRECTORY_SEPARATOR . 'Fakes' . DIRECTORY_SEPARATOR . 'FakeHttpTransport.php';
require __DIR__ . DIRECTORY_SEPARATOR . 'Fakes' . DIRECTORY_SEPARATOR . 'MemoryTokenCache.php';
require __DIR__ . DIRECTORY_SEPARATOR . 'Fakes' . DIRECTORY_SEPARATOR . 'NoopRateLimiter.php';

final class TestSuite
{
    private int $passed = 0;
    private int $failed = 0;

    public function run(string $name, callable $test): void
    {
        try {
            $test();
            $this->passed++;
            echo "PASS  {$name}\n";
        } catch (Throwable $exception) {
            $this->failed++;
            echo "FAIL  {$name}: " . get_class($exception) . "\n";
        }
    }

    public function same(mixed $expected, mixed $actual): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException('Values differ.');
        }
    }

    public function true(bool $value): void
    {
        if (!$value) {
            throw new RuntimeException('Expected condition to be true.');
        }
    }

    public function throws(callable $callable): void
    {
        try {
            $callable();
        } catch (Throwable) {
            return;
        }
        throw new RuntimeException('Expected an exception.');
    }

    public function finish(): never
    {
        echo "\n{$this->passed} passed; {$this->failed} failed.\n";
        exit($this->failed === 0 ? 0 : 1);
    }
}

$suite = new TestSuite();
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('PRAGMA foreign_keys = ON');

$suite->run('all SQLite migrations apply and FTS5 indexes messages', function () use ($pdo, $suite): void {
    (new Migrator())->migrate($pdo, dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations');
    $count = (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table'")->fetchColumn();
    $suite->true($count >= 40);
    $pdo->exec("INSERT INTO users (username, email, password_hash, role, status, timezone, created_at, updated_at) VALUES ('test', 'test@example.invalid', 'hash', 'user', 'active', 'UTC', 'now', 'now')");
    $pdo->exec("INSERT INTO sessions_cache (owner_user_id, ns_domain, session_id, created_at, updated_at) VALUES (1, 'example.invalid', 'session-1', 'now', 'now')");
    $pdo->exec("INSERT INTO messages (owner_user_id, session_id, ns_message_id, direction, text, occurred_at, created_at, updated_at) VALUES (1, 'session-1', 'message-1', 'inbound', 'migration test phrase', 'now', 'now', 'now')");
    $matches = (int) $pdo->query("SELECT COUNT(*) FROM message_search WHERE message_search MATCH 'phrase'")->fetchColumn();
    $suite->same(1, $matches);
});

$suite->run('libsodium encryption round-trip and tamper rejection', function () use ($suite): void {
    $crypto = new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    $encrypted = $crypto->encrypt('private-setting');
    $suite->same('private-setting', $crypto->decrypt($encrypted));
    $suite->throws(static fn () => $crypto->decrypt(substr($encrypted, 0, -3) . 'bad'));
});

$suite->run('OAuth token cache encrypts stored access and refresh tokens', function () use ($pdo, $suite): void {
    $crypto = new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    $cache = new SqliteTokenCache($pdo, $crypto);
    $cache->put(new TokenData('private-access-token', 'private-refresh-token', time() - 10));
    $stored = $pdo->query("SELECT token_ciphertext FROM ns_token_cache WHERE cache_key = 'service'")->fetchColumn();
    $suite->true(is_string($stored) && !str_contains($stored, 'private-access-token') && !str_contains($stored, 'private-refresh-token'));
    $restored = $cache->get();
    $suite->same('private-access-token', $restored?->accessToken);
    $suite->same('private-refresh-token', $restored?->refreshToken);
    $cache->clear();
});

$suite->run('settings validation preserves blank secret fields', function () use ($suite): void {
    $current = SettingsRepository::defaults();
    $current['netsapiens']['api_key'] = 'keep-this-key';
    $input = [
        'app_name' => 'SMSApp', 'timezone' => 'Asia/Manila', 'base_url' => 'https://pbx.example.invalid',
        'api_version_path' => '/ns-api/v2', 'auth_mode' => 'api_key', 'verify_tls' => '1',
        'connect_timeout' => '5', 'request_timeout' => '20', 'rate_limit_per_minute' => '60',
        'api_key' => '', 'client_secret' => '', 'password' => '', 'client_id' => '',
        'username' => '', 'default_domain' => '', 'reseller' => '',
    ];
    $result = (new SettingsValidator())->validate($input, $current);
    $suite->same([], $result['errors']);
    $suite->same('keep-this-key', $result['settings']['netsapiens']['api_key']);
    $suite->true(in_array('app.timezone', $result['changed'], true));
});

$suite->run('Argon2id password hash verifies and rejects a wrong value', function () use ($suite): void {
    $hasher = new PasswordHasher();
    $hash = $hasher->hash('a-long-test-password-42');
    $suite->true($hasher->verify('a-long-test-password-42', $hash));
    $suite->same(false, $hasher->verify('wrong-password', $hash));
});

$suite->run('login rate limit locks after repeated failures', function () use ($pdo, $suite): void {
    $throttle = new LoginThrottle($pdo);
    for ($i = 0; $i < 8; $i++) {
        $throttle->recordFailure('192.0.2.44', 'test-account');
    }
    $suite->true($throttle->isLocked('192.0.2.44', 'test-account'));
    $throttle->clear('192.0.2.44', 'test-account');
    $suite->same(false, $throttle->isLocked('192.0.2.44', 'test-account'));
});

$suite->run('SQLite API rate limiter reserves a request slot', function () use ($pdo, $suite): void {
    $started = microtime(true);
    (new SqliteRateLimiter($pdo))->waitForSlot(600);
    $suite->true(microtime(true) - $started < 1.0);
    $nextSlot = (int) $pdo->query("SELECT next_slot_us FROM api_rate_limits WHERE bucket = 'netsapiens'")->fetchColumn();
    $suite->true($nextSlot > (int) floor(microtime(true) * 1_000_000) - 1_000_000);
});

$suite->run('API key connection and token checks use documented endpoints', function () use ($suite): void {
    $tempFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'smsapp-test-' . bin2hex(random_bytes(6)) . '.enc';
    $crypto = new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    $repository = new SettingsRepository($tempFile, $crypto);
    $settings = SettingsRepository::defaults();
    $settings['netsapiens']['base_url'] = 'https://pbx.example.invalid';
    $settings['netsapiens']['api_key'] = 'test-api-key';
    $repository->save($settings);
    $transport = new FakeHttpTransport(static function (string $method, string $url, array $headers): HttpResponse {
        if (str_ends_with($url, '/version')) {
            if (!in_array('Authorization: Bearer test-api-key', $headers, true)) {
                return new HttpResponse(401, [], '{"code":401,"message":"denied"}');
            }
            return new HttpResponse(200, [], '{"apiversion":"v44.4","hostname":"pbx.example.invalid"}');
        }
        if (str_ends_with($url, '/apikeys/~')) {
            return new HttpResponse(200, [], '{"key-id":"nsd-123dsa23"}');
        }
        return new HttpResponse(404, [], '{}');
    });
    $client = new NetSapiensClient($repository, $transport, new MemoryTokenCache(), new NoopRateLimiter(), new Logger(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'smsapp-test.log'));
    $suite->same(true, $client->testConnection()->success);
    $suite->same(true, $client->testToken()->success);
    $suite->true(str_ends_with($transport->requests[0]['url'], '/ns-api/v2/version'));
    $suite->true(str_ends_with($transport->requests[1]['url'], '/ns-api/v2/apikeys/~'));
    @unlink($tempFile);
});

$suite->run('OAuth password and refresh grants follow the v44.4 request schemas', function () use ($suite): void {
    $tempFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'smsapp-test-' . bin2hex(random_bytes(6)) . '.enc';
    $crypto = new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    $repository = new SettingsRepository($tempFile, $crypto);
    $settings = SettingsRepository::defaults();
    $settings['netsapiens'] = array_replace($settings['netsapiens'], [
        'base_url' => 'https://pbx.example.invalid', 'auth_mode' => 'oauth', 'client_id' => 'client-id',
        'client_secret' => 'client-secret', 'username' => 'service@example.invalid', 'password' => 'service-password',
    ]);
    $repository->save($settings);
    $transport = new FakeHttpTransport(static function (string $method, string $url, array $headers, ?string $body, int $index): HttpResponse {
        if (str_ends_with($url, '/tokens')) {
            $request = json_decode((string) $body, true);
            if (($request['grant_type'] ?? '') === 'password') {
                return new HttpResponse(200, [], '{"access_token":"access-one","expires_in":3600,"refresh_token":"refresh-one"}');
            }
            if (($request['grant_type'] ?? '') === 'refresh_token') {
                return new HttpResponse(200, [], '{"access_token":"access-two","expires_in":3600,"refresh_token":"refresh-two"}');
            }
        }
        if (str_ends_with($url, '/version')) {
            if (in_array('Authorization: Bearer access-one', $headers, true)) {
                return new HttpResponse(401, [], '{"code":401,"message":"expired"}');
            }
            if (in_array('Authorization: Bearer access-two', $headers, true)) {
                return new HttpResponse(200, [], '{"apiversion":"v44.4","hostname":"pbx.example.invalid"}');
            }
        }
        return new HttpResponse(500, [], '{}');
    });
    $cache = new MemoryTokenCache();
    $client = new NetSapiensClient($repository, $transport, $cache, new NoopRateLimiter(), new Logger(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'smsapp-test.log'));
    $suite->same(true, $client->testConnection()->success);
    $suite->same(4, count($transport->requests));
    $passwordRequest = json_decode((string) $transport->requests[0]['body'], true);
    $suite->same(['grant_type', 'client_id', 'client_secret', 'username', 'password'], array_keys($passwordRequest));
    $refreshRequest = json_decode((string) $transport->requests[2]['body'], true);
    $suite->same(['grant_type', 'client_id', 'client_secret', 'refresh_token'], array_keys($refreshRequest));
    $suite->same('refresh-two', $cache->get()?->refreshToken);

    $testCache = new MemoryTokenCache();
    $testCache->put(new TokenData('cached-access', 'cached-refresh', time() + 3600));
    $testTransport = new FakeHttpTransport(static function (string $method, string $url, array $headers, ?string $body): HttpResponse {
        if (str_ends_with($url, '/tokens') && is_string($body)) {
            $request = json_decode($body, true);
            if (($request['grant_type'] ?? '') === 'refresh_token') {
                return new HttpResponse(200, [], '{"access_token":"verified-access","expires_in":3600,"refresh_token":"verified-refresh"}');
            }
        }
        return new HttpResponse(500, [], '{}');
    });
    $tokenClient = new NetSapiensClient($repository, $testTransport, $testCache, new NoopRateLimiter(), new Logger(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'smsapp-test.log'));
    $tokenResult = $tokenClient->testToken();
    $suite->same(true, $tokenResult->success);
    $tokenPayload = json_decode((string) $testTransport->requests[0]['body'], true);
    $suite->same('refresh_token', $tokenPayload['grant_type'] ?? null);
    $suite->same('verified-refresh', $testCache->get()?->refreshToken);
    @unlink($tempFile);
});

$suite->run('CSRF tokens require constant-time matching', function () use ($suite): void {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $csrf = new Csrf();
    $token = $csrf->token();
    $csrf->validate($token);
    $suite->throws(static fn () => $csrf->validate('incorrect-token'));
    $_SESSION = [];
    session_write_close();
});

$suite->run('subdirectory mounts prefix generated URLs and normalize incoming routes', function () use ($suite): void {
    $oldServer = $_SERVER;
    $oldGet = $_GET;
    $oldPost = $_POST;
    $oldEnvironmentBasePath = getenv('SMSAPP_BASE_PATH');
    try {
        $_SERVER['SMSAPP_BASE_PATH'] = '/smsapp/';
        $_SERVER['SCRIPT_NAME'] = '/smsapp/public/index.php';
        $_SERVER['REQUEST_URI'] = '/smsapp/install?retry=1';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '192.0.2.55';
        $_SERVER['HTTP_USER_AGENT'] = 'subdirectory-test';
        $_GET = ['retry' => '1'];
        $_POST = [];

        $request = Request::fromGlobals();
        $suite->same('/install', $request->path);
        $suite->same('/smsapp', Paths::basePath());
        $suite->same('/smsapp/install', Paths::url('/install'));
        $suite->same('/smsapp/install?retry=1', Paths::url('/install?retry=1'));
        $suite->same('/smsapp/login', Paths::url('/smsapp/login'));
        $suite->same('/smsapp?tab=home', Paths::url('/smsapp?tab=home'));
        $suite->same('/smsapp/login?installed=1', Response::redirect('/login?installed=1')->headers['Location']);
        $suite->same('/smsapp/assets/css/app.css', app_url('/assets/css/app.css'));

        putenv('SMSAPP_BASE_PATH=');
        unset($_SERVER['SMSAPP_BASE_PATH']);
        $suite->same('/smsapp', Paths::basePath());
        $suite->same('/install', Request::fromGlobals()->path);
    } finally {
        if ($oldEnvironmentBasePath === false) {
            putenv('SMSAPP_BASE_PATH');
        } else {
            putenv('SMSAPP_BASE_PATH=' . $oldEnvironmentBasePath);
        }
        $_SERVER = $oldServer;
        $_GET = $oldGet;
        $_POST = $oldPost;
    }
});

$suite->run('router matches named path parameters without a framework', function () use ($suite): void {
    $router = new Router(new Csrf());
    $router->get('/admin/users/{id}/status', static fn (Request $request, array $params): Response => Response::json(['id' => $params['id'] ?? '']));
    $response = $router->dispatch(new Request('GET', '/admin/users/42/status', [], [], [], '192.0.2.1', 'test'));
    $body = json_decode($response->body, true);
    $suite->same('42', $body['id'] ?? null);
});

$suite->finish();
