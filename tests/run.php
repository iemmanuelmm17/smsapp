<?php
declare(strict_types=1);

use SmsApp\Config\SettingsRepository;
use SmsApp\Config\SettingsValidator;
use SmsApp\Database\Migrator;
use SmsApp\Database\Seeder;
use SmsApp\Database\SqliteRateLimiter;
use SmsApp\Database\SqliteTokenCache;
use SmsApp\Http\Request;
use SmsApp\Http\Response;
use SmsApp\Http\Router;
use SmsApp\Http\Controllers\WebhookController;
use SmsApp\Messaging\AutoReplyRulesService;
use SmsApp\Messaging\InboxService;
use SmsApp\Messaging\InboundAutomationService;
use SmsApp\Messaging\MessageSyncService;
use SmsApp\Messaging\MediaStorage;
use SmsApp\Messaging\OutboundService;
use SmsApp\Messaging\OutboundWorker;
use SmsApp\Messaging\PhoneNumber;
use SmsApp\Messaging\QuietHours;
use SmsApp\Messaging\SubscriptionManager;
use SmsApp\Messaging\WebhookEventProcessor;
use SmsApp\NetSapiens\DTO\HttpResponse;
use SmsApp\NetSapiens\DTO\TokenData;
use SmsApp\NetSapiens\NetSapiensClient;
use SmsApp\NetSapiens\NetSapiensException;
use SmsApp\Security\Csrf;
use SmsApp\Security\LoginThrottle;
use SmsApp\Security\PasswordHasher;
use SmsApp\Support\Crypto;
use SmsApp\Support\Logger;
use SmsApp\Support\Paths;
use SmsApp\Tests\Fakes\FakeHttpTransport;
use SmsApp\Tests\Fakes\FakeMessagingProvider;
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
require __DIR__ . DIRECTORY_SEPARATOR . 'Fakes' . DIRECTORY_SEPARATOR . 'FakeMessagingProvider.php';

function insertPhase2Subscription(PDO $pdo, Crypto $crypto, int $ownerId, string $model, string $externalId, string $secret): array
{
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $callbackUrl = 'https://sms.example.invalid/smsapp/webhooks/' . $secret;
    $insert = $pdo->prepare(
        'INSERT INTO ns_subscriptions (
            external_id, model, subscription_domain, subscription_user, post_url_hash, status, created_at, updated_at,
            owner_user_id, callback_secret_hash, callback_secret_ciphertext, callback_url_ciphertext
         ) VALUES (:external_id, :model, :domain, :user, :post_url_hash, \'active\', :created_at, :updated_at,
            :owner_user_id, :secret_hash, :secret_ciphertext, :url_ciphertext)'
    );
    $insert->execute([
        ':external_id' => $externalId,
        ':model' => $model,
        ':domain' => 'example.invalid',
        ':user' => 'alice',
        ':post_url_hash' => hash('sha256', $callbackUrl),
        ':created_at' => $now,
        ':updated_at' => $now,
        ':owner_user_id' => $ownerId,
        ':secret_hash' => hash('sha256', $secret),
        ':secret_ciphertext' => $crypto->encrypt($secret),
        ':url_ciphertext' => $crypto->encrypt($callbackUrl),
    ]);
    $query = $pdo->prepare('SELECT * FROM ns_subscriptions WHERE external_id = :id LIMIT 1');
    $query->execute([':id' => $externalId]);
    return $query->fetch();
}

function phase2WebhookRequest(string $secret, string $externalId, array $events, ?string $correlationId = null): Request
{
    return new Request(
        'POST',
        '/webhooks/' . $secret,
        [],
        [],
        ['content-type' => 'application/json', 'x-correlation-id' => $correlationId ?? $externalId],
        '192.0.2.77',
        'Phase2 fake provider',
        json_encode($events, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
    );
}

function phase4Database(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    (new Migrator())->migrate($pdo, dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations');
    $now = '2026-12-15T00:00:00Z';
    $pdo->exec("INSERT INTO users (username, email, password_hash, role, status, timezone, created_at, updated_at)
        VALUES ('outbound-owner', 'outbound-owner@example.invalid', 'hash', 'user', 'active', 'Asia/Manila', '{$now}', '{$now}')");
    $pdo->exec("INSERT INTO user_ns_links (user_id, ns_user, ns_domain, timezone, created_at, updated_at)
        VALUES (1, 'alice', 'example.invalid', 'Asia/Manila', '{$now}', '{$now}')");
    $pdo->exec("INSERT INTO sms_numbers (ns_number, ns_domain, owner_ns_user, label, active, created_at, updated_at)
        VALUES ('15557654321', 'example.invalid', 'alice', 'Support', 1, '{$now}', '{$now}')");
    $pdo->exec("INSERT INTO user_numbers (user_id, sms_number_id, assigned_at) VALUES (1, 1, '{$now}')");
    return $pdo;
}

function insertPhase5InboundMessage(PDO $pdo, int $ownerId, string $messageId, string $body, string $remote, string $sms, string $domain = 'example.invalid', ?string $occurredAt = null): int
{
    $occurredAt ??= gmdate('Y-m-d\TH:i:s\Z');
    $sessionId = 'phase5-session-' . $messageId;
    $session = $pdo->prepare(
        'INSERT INTO sessions_cache (owner_user_id, ns_domain, session_id, remote, smsani, created_at, updated_at)
         VALUES (:owner, :domain, :session, :remote, :sms, :created, :updated)'
    );
    $session->execute([
        ':owner' => $ownerId,
        ':domain' => $domain,
        ':session' => $sessionId,
        ':remote' => $remote,
        ':sms' => $sms,
        ':created' => $occurredAt,
        ':updated' => $occurredAt,
    ]);
    $message = $pdo->prepare(
        "INSERT INTO messages (owner_user_id, session_id, ns_message_id, direction, text, from_num, to_num,
            occurred_at, source, created_at, updated_at)
         VALUES (:owner, :session, :message, 'inbound', :text, :remote, :sms, :occurred, 'netsapiens', :created, :updated)"
    );
    $message->execute([
        ':owner' => $ownerId,
        ':session' => $sessionId,
        ':message' => $messageId,
        ':text' => $body,
        ':remote' => $remote,
        ':sms' => $sms,
        ':occurred' => $occurredAt,
        ':created' => $occurredAt,
        ':updated' => $occurredAt,
    ]);
    return (int) $pdo->lastInsertId();
}

/** @param list<string> $triggers @param array<int,array{start:string,end:string}> $windows */
function insertPhase5Rule(PDO $pdo, int $ownerId, string $sms, string $name, int $priority, string $scheduleType, string $timezone, string $response, array $triggers, int $cooldownHours = 0, ?string $startsAt = null, ?string $endsAt = null, array $windows = []): int
{
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $insert = $pdo->prepare(
        'INSERT INTO auto_replies (owner_user_id, sms_number, name, priority, enabled, schedule_type, starts_at, ends_at,
            timezone, message_text, keyword_triggers, cooldown_hours, created_at, updated_at)
         VALUES (:owner, :sms, :name, :priority, 1, :schedule, :starts, :ends, :timezone, :response, :triggers, :cooldown, :created, :updated)'
    );
    $insert->execute([
        ':owner' => $ownerId,
        ':sms' => $sms,
        ':name' => $name,
        ':priority' => $priority,
        ':schedule' => $scheduleType,
        ':starts' => $startsAt,
        ':ends' => $endsAt,
        ':timezone' => $timezone,
        ':response' => $response,
        ':triggers' => json_encode($triggers, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ':cooldown' => $cooldownHours,
        ':created' => $now,
        ':updated' => $now,
    ]);
    $ruleId = (int) $pdo->lastInsertId();
    $window = $pdo->prepare(
        'INSERT INTO auto_reply_windows (auto_reply_id, day_of_week, enabled, start_time, end_time, window_order, created_at)
         VALUES (:rule, :day, 1, :start, :end, 0, :created)'
    );
    foreach ($windows as $day => $range) {
        $window->execute([
            ':rule' => $ruleId,
            ':day' => (int) $day,
            ':start' => $range['start'],
            ':end' => $range['end'],
            ':created' => $now,
        ]);
    }
    return $ruleId;
}

function insertPhase5Owner(PDO $pdo, string $username, string $email, string $nsUser, string $domain, string $sms): int
{
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $user = $pdo->prepare("INSERT INTO users (username, email, password_hash, role, status, timezone, created_at, updated_at)
        VALUES (:username, :email, 'hash', 'user', 'active', 'UTC', :created, :updated)");
    $user->execute([':username' => $username, ':email' => $email, ':created' => $now, ':updated' => $now]);
    $ownerId = (int) $pdo->lastInsertId();
    $link = $pdo->prepare("INSERT INTO user_ns_links (user_id, ns_user, ns_domain, timezone, created_at, updated_at) VALUES (:owner, :user, :domain, 'UTC', :created, :updated)");
    $link->execute([':owner' => $ownerId, ':user' => $nsUser, ':domain' => $domain, ':created' => $now, ':updated' => $now]);
    $sender = $pdo->prepare("INSERT INTO sms_numbers (ns_number, ns_domain, owner_ns_user, label, active, created_at, updated_at) VALUES (:sms, :domain, :user, 'Test sender', 1, :created, :updated)");
    $sender->execute([':sms' => $sms, ':domain' => $domain, ':user' => $nsUser, ':created' => $now, ':updated' => $now]);
    $numberId = (int) $pdo->lastInsertId();
    $assignment = $pdo->prepare('INSERT INTO user_numbers (user_id, sms_number_id, assigned_at) VALUES (:owner, :number, :assigned)');
    $assignment->execute([':owner' => $ownerId, ':number' => $numberId, ':assigned' => $now]);
    return $ownerId;
}

function insertPhase5AdditionalSender(PDO $pdo, int $ownerId, string $sms, string $label = 'Extra sender'): void
{
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $link = $pdo->prepare('SELECT ns_user, ns_domain FROM user_ns_links WHERE user_id = :owner LIMIT 1');
    $link->execute([':owner' => $ownerId]);
    $identity = $link->fetch(PDO::FETCH_ASSOC);
    if (!is_array($identity)) {
        throw new RuntimeException('A test owner link is missing.');
    }
    $sender = $pdo->prepare('INSERT INTO sms_numbers (ns_number, ns_domain, owner_ns_user, label, active, created_at, updated_at) VALUES (:sms, :domain, :user, :label, 1, :created, :updated)');
    $sender->execute([':sms' => $sms, ':domain' => $identity['ns_domain'], ':user' => $identity['ns_user'], ':label' => $label, ':created' => $now, ':updated' => $now]);
    $assignment = $pdo->prepare('INSERT INTO user_numbers (user_id, sms_number_id, assigned_at) VALUES (:owner, :number, :assigned)');
    $assignment->execute([':owner' => $ownerId, ':number' => (int) $pdo->lastInsertId(), ':assigned' => $now]);
}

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
    $suite->true($count >= 42);
    $suite->same(7, (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn());
    $pdo->exec("INSERT INTO users (username, email, password_hash, role, status, timezone, created_at, updated_at) VALUES ('test', 'test@example.invalid', 'hash', 'user', 'active', 'UTC', 'now', 'now')");
    $pdo->exec("INSERT INTO sessions_cache (owner_user_id, ns_domain, session_id, created_at, updated_at) VALUES (1, 'example.invalid', 'session-1', 'now', 'now')");
    $pdo->exec("INSERT INTO messages (owner_user_id, session_id, ns_message_id, direction, text, occurred_at, created_at, updated_at) VALUES (1, 'session-1', 'message-1', 'inbound', 'migration test phrase', 'now', 'now', 'now')");
    $matches = (int) $pdo->query("SELECT COUNT(*) FROM message_search WHERE message_search MATCH 'phrase'")->fetchColumn();
    $suite->same(1, $matches);
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('Phase 2 and 3 migrations upgrade a database that already applied Phase 1', function () use ($suite): void {
    $upgradePdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $upgradePdo->exec('PRAGMA foreign_keys = ON');
    $upgradePdo->exec('CREATE TABLE schema_migrations (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
    $migrationDirectory = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations';
    foreach (['001_core.sql', '002_messaging.sql', '003_search.sql'] as $version) {
        $sql = file_get_contents($migrationDirectory . DIRECTORY_SEPARATOR . $version);
        $upgradePdo->exec((string) $sql);
        $mark = $upgradePdo->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (:version, :applied_at)');
        $mark->execute([':version' => $version, ':applied_at' => '2026-12-15T00:00:00Z']);
    }
    (new Migrator())->migrate($upgradePdo, $migrationDirectory);
    $versions = $upgradePdo->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
    $suite->same(7, count($versions));
    $subscriptionColumns = array_column($upgradePdo->query('PRAGMA table_info(ns_subscriptions)')->fetchAll(), 'name');
    $suite->true(in_array('callback_secret_hash', $subscriptionColumns, true));
    $suite->true(in_array('callback_url_ciphertext', $subscriptionColumns, true));
    $sessionColumns = array_column($upgradePdo->query('PRAGMA table_info(sessions_cache)')->fetchAll(), 'name');
    $suite->true(in_array('local_read_status', $sessionColumns, true));
    $scheduledColumns = array_column($upgradePdo->query('PRAGMA table_info(scheduled_messages)')->fetchAll(), 'name');
    $suite->true(in_array('idempotency_key', $scheduledColumns, true));
    $suite->true(in_array('recipients_json', $scheduledColumns, true));
    $suite->true(in_array('message_type', $scheduledColumns, true));
    $suite->same(1, (int) $upgradePdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'messaging_preferences'")->fetchColumn());
});

$suite->run('Phase 5 migration upgrades a Phase 4 database without losing queued work', function () use ($suite): void {
    $upgradePdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $upgradePdo->exec('PRAGMA foreign_keys = ON');
    $upgradePdo->exec('CREATE TABLE schema_migrations (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
    $migrationDirectory = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations';
    $applied = array_slice(glob($migrationDirectory . DIRECTORY_SEPARATOR . '*.sql') ?: [], 0, 6);
    foreach ($applied as $file) {
        $upgradePdo->exec((string) file_get_contents($file));
        $mark = $upgradePdo->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (:version, :applied_at)');
        $mark->execute([':version' => basename($file), ':applied_at' => '2026-12-15T00:00:00Z']);
    }
    $upgradePdo->exec("INSERT INTO users (username, email, password_hash, role, status, timezone, created_at, updated_at)
        VALUES ('phase5-upgrade', 'phase5-upgrade@example.invalid', 'hash', 'user', 'active', 'UTC', '2026-12-15T00:00:00Z', '2026-12-15T00:00:00Z')");
    $upgradePdo->exec("INSERT INTO scheduled_messages (owner_user_id, sms_number, recipient_number, body, scheduled_at, timezone, status, created_at, updated_at)
        VALUES (1, '15557654321', '15551234567', 'existing queued message', '2026-12-16T00:00:00Z', 'UTC', 'queued', '2026-12-15T00:00:00Z', '2026-12-15T00:00:00Z')");

    (new Migrator())->migrate($upgradePdo, $migrationDirectory);
    $suite->same(7, (int) $upgradePdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn());
    $suite->same('existing queued message', $upgradePdo->query('SELECT body FROM scheduled_messages WHERE id = 1')->fetchColumn());
    $suite->same('queued', $upgradePdo->query('SELECT status FROM scheduled_messages WHERE id = 1')->fetchColumn());
    $columns = array_column($upgradePdo->query('PRAGMA table_info(scheduled_messages)')->fetchAll(), 'name');
    foreach (['source_message_id', 'auto_reply_rule_id', 'compliance_kind'] as $column) {
        $suite->true(in_array($column, $columns, true));
    }
    $suite->same(1, (int) $upgradePdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'auto_reply_events'")->fetchColumn());
    $suite->same(1, (int) $upgradePdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'idx_scheduled_source_message'")->fetchColumn());

    $upgradePdo->exec("INSERT INTO sessions_cache (owner_user_id, ns_domain, session_id, created_at, updated_at)
        VALUES (1, 'example.invalid', 'phase5-upgrade-session', 'now', 'now')");
    $upgradePdo->exec("INSERT INTO messages (owner_user_id, session_id, ns_message_id, direction, text, from_num, to_num, occurred_at, created_at, updated_at)
        VALUES (1, 'phase5-upgrade-session', 'phase5-upgrade-message', 'inbound', 'STOP', '15551234567', '15557654321', '2026-12-15T00:00:00Z', 'now', 'now')");
    $messageId = (int) $upgradePdo->lastInsertId();
    $attach = $upgradePdo->prepare('UPDATE scheduled_messages SET source_message_id = :message WHERE id = 1');
    $attach->execute([':message' => $messageId]);
    $suite->throws(static function () use ($upgradePdo, $messageId): void {
        $duplicate = $upgradePdo->prepare("INSERT INTO scheduled_messages (owner_user_id, sms_number, recipient_number, body, scheduled_at, timezone, status, created_at, updated_at, source_message_id)
            VALUES (1, '15557654321', '15551234567', 'duplicate source', '2026-12-16T00:00:00Z', 'UTC', 'queued', 'now', 'now', :message)");
        $duplicate->execute([':message' => $messageId]);
    });
    $suite->same([], $upgradePdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('Phase 3 inbox pagination, FTS filters, folders, read state, and complete cached threads', function () use ($suite): void {
    $inboxPdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $inboxPdo->exec('PRAGMA foreign_keys = ON');
    (new Migrator())->migrate($inboxPdo, dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations');
    $inboxPdo->exec("INSERT INTO users (username, email, password_hash, role, status, timezone, created_at, updated_at) VALUES
        ('inbox-owner', 'inbox-owner@example.invalid', 'hash', 'user', 'active', 'UTC', 'now', 'now'),
        ('other-owner', 'other-owner@example.invalid', 'hash', 'user', 'active', 'UTC', 'now', 'now')");
    $seeder = new Seeder();
    $seeder->seedFirstUser($inboxPdo, 1);
    $seeder->seedFirstUser($inboxPdo, 2);
    $insertSession = static function (string $id, string $timestamp, string $preview, string $status, string $type, string $remote) use ($inboxPdo): void {
        $statement = $inboxPdo->prepare(
            'INSERT INTO sessions_cache (owner_user_id, ns_domain, session_id, remote, smsani, last_timestamp,
                last_mesg, last_sender, last_status, last_mesg_type, created_at, updated_at)
             VALUES (1, \'example.invalid\', :session_id, :remote, \'15550000000\', :last_timestamp,
                :last_mesg, \'alice\', :last_status, :last_mesg_type, \'now\', \'now\')'
        );
        $statement->execute([
            ':session_id' => $id,
            ':remote' => $remote,
            ':last_timestamp' => $timestamp,
            ':last_mesg' => $preview,
            ':last_status' => $status,
            ':last_mesg_type' => $type,
        ]);
    };
    $insertSession('session-alpha', '2026-12-15T12:00:00Z', 'Latest alpha preview', 'unread', 'sms', '+1 (555) 0100');
    $insertSession('session-bravo', '2026-12-15T12:00:00Z', 'Bravo preview', 'read', 'mms', '15550002000');
    $insertSession('session-charlie', '2026-12-15T11:00:00Z', 'Charlie preview', 'read', 'sms', '15550003000');
    $insertSession('session-delta', '2026-12-15T10:00:00Z', 'Delta preview', 'unread', 'mms', '15550004000');
    $insertMessage = static function (string $messageId, string $sessionId, string $occurredAt, string $text, string $from, string $to = '') use ($inboxPdo): void {
        $statement = $inboxPdo->prepare(
            'INSERT INTO messages (owner_user_id, session_id, ns_message_id, direction, type, text, from_num, to_num,
                occurred_at, created_at, updated_at)
             VALUES (1, :session_id, :message_id, \'inbound\', \'sms\', :text, :from_num, :to_num,
                :occurred_at, \'now\', \'now\')'
        );
        $statement->execute([
            ':session_id' => $sessionId,
            ':message_id' => $messageId,
            ':text' => $text,
            ':from_num' => $from,
            ':to_num' => $to,
            ':occurred_at' => $occurredAt,
        ]);
    };
    $insertMessage('thread-message-1', 'session-alpha', '2026-12-15T08:00:00Z', 'first older message', '+1 (555) 0100');
    $insertMessage('thread-message-2', 'session-alpha', '2026-12-15T09:00:00Z', 'second older message', '+1 (555) 0100');
    $insertMessage('thread-message-3', 'session-alpha', '2026-12-15T10:00:00Z', 'rare focus project code', '+1 (555) 0100');
    $insertMessage('thread-message-4', 'session-alpha', '2026-12-15T11:00:00Z', 'latest thread answer', '+1 (555) 0100');
    $insertMessage('bravo-number-message', 'session-bravo', '2026-12-15T10:00:00Z', 'call me today', '15550002000');
    $insertMessage('charlie-orchid-message', 'session-charlie', '2026-12-15T09:00:00Z', 'orchid', '15550003000');
    $insertMessage('charlie-garden-message', 'session-charlie', '2026-12-15T10:00:00Z', 'garden', '15550003000');

    $inbox = new InboxService($inboxPdo);
    $folders = $inbox->foldersForOwner(1);
    $filters = $inbox->normalizeFilters([], $folders);
    $firstPage = $inbox->pageSessions(1, $filters, null, 2);
    $suite->same(['session-bravo', 'session-alpha'], array_column($firstPage['sessions'], 'session_id'));
    $suite->true($firstPage['has_more'] && is_string($firstPage['next_cursor']));
    $suite->same('Latest alpha preview', $firstPage['sessions'][1]['last_mesg'] ?? null);
    $secondPage = $inbox->pageSessions(1, $filters, $firstPage['next_cursor'], 2);
    $suite->same(['session-charlie', 'session-delta'], array_column($secondPage['sessions'], 'session_id'));
    $suite->same(false, $secondPage['has_more']);
    $suite->same(4, count($firstPage['sessions']) + count($secondPage['sessions']));
    $suite->throws(static fn () => $inbox->pageSessions(1, $filters, 'bad!cursor', 2));

    $searchFilters = $inbox->normalizeFilters(['q' => 'rare focus'], $folders);
    $searched = $inbox->pageSessions(1, $searchFilters);
    $suite->same(['session-alpha'], array_column($searched['sessions'], 'session_id'));
    $numberFilters = $inbox->normalizeFilters(['q' => '555 0100'], $folders);
    $suite->same(['session-alpha'], array_column($inbox->pageSessions(1, $numberFilters)['sessions'], 'session_id'));
    $splitMessageTerms = $inbox->normalizeFilters(['q' => 'orchid garden'], $folders);
    $suite->same([], $inbox->pageSessions(1, $splitMessageTerms)['sessions']);
    $combinedFilters = $inbox->normalizeFilters(['q' => 'rare focus', 'status' => 'unread', 'type' => 'sms'], $folders);
    $suite->same(['session-alpha'], array_column($inbox->pageSessions(1, $combinedFilters)['sessions'], 'session_id'));

    $latestThread = $inbox->thread(1, 'session-alpha', $filters, null, 2);
    $suite->same(['thread-message-3', 'thread-message-4'], array_column($latestThread['messages'], 'ns_message_id'));
    $suite->true($latestThread['has_older'] && $latestThread['is_latest']);
    $olderThread = $inbox->thread(1, 'session-alpha', $filters, $latestThread['older_cursor'], 2);
    $suite->same(['thread-message-1', 'thread-message-2'], array_column($olderThread['messages'], 'ns_message_id'));
    $suite->same(false, $olderThread['has_older']);
    $suite->same(false, $olderThread['is_latest']);

    $inbox->setReadStatus(1, 'session-alpha', false);
    $localStateQuery = $inboxPdo->prepare('SELECT last_status, local_read_status FROM sessions_cache WHERE owner_user_id = 1 AND session_id = :session_id');
    $localStateQuery->execute([':session_id' => 'session-alpha']);
    $localState = $localStateQuery->fetch();
    $suite->same('unread', $localState['last_status'] ?? null);
    $suite->same('read', $localState['local_read_status'] ?? null);
    $readFilters = $inbox->normalizeFilters(['status' => 'read'], $folders);
    $suite->true(in_array('session-alpha', array_column($inbox->pageSessions(1, $readFilters)['sessions'], 'session_id'), true));
    $inbox->setReadStatus(1, 'session-alpha', true);
    $unreadFilters = $inbox->normalizeFilters(['status' => 'unread'], $folders);
    $suite->true(in_array('session-alpha', array_column($inbox->pageSessions(1, $unreadFilters)['sessions'], 'session_id'), true));

    $inbox->moveToFolder(1, 'session-alpha', 'deleted');
    $deletedFilters = $inbox->normalizeFilters(['folder' => 'deleted'], $folders);
    $suite->same(['session-alpha'], array_column($inbox->pageSessions(1, $deletedFilters)['sessions'], 'session_id'));
    $suite->same(false, in_array('session-alpha', array_column($inbox->pageSessions(1, $filters)['sessions'], 'session_id'), true));
    $inbox->moveToFolder(1, 'session-alpha', 'inbox');
    $suite->true(in_array('session-alpha', array_column($inbox->pageSessions(1, $filters)['sessions'], 'session_id'), true));
    $inbox->moveToFolder(1, 'session-delta', 'spam');
    $spamFilters = $inbox->normalizeFilters(['folder' => 'spam'], $folders);
    $suite->same(['session-delta'], array_column($inbox->pageSessions(1, $spamFilters)['sessions'], 'session_id'));
    $inbox->moveToFolder(1, 'session-delta', 'inbox');
    $suite->throws(static fn () => $inbox->moveToFolder(2, 'session-alpha', 'deleted'));
    $suite->throws(static fn () => $inbox->setReadStatus(2, 'session-alpha', true));
});

$suite->run('Phase 4 phone normalization and quiet-hours deferral use the configured local timezone', function () use ($suite): void {
    $suite->same('15551234567', PhoneNumber::normalize('+1 (555) 123-4567'));
    $suite->same(['15551234567', '15557654321'], PhoneNumber::parseList("+1 555 123 4567\n15557654321\n15551234567", 10));
    $suite->throws(static fn () => PhoneNumber::normalize('abc'));
    $quiet = new QuietHours();
    $preferences = [
        'quiet_hours_enabled' => 1,
        'quiet_hours_start' => '21:00',
        'quiet_hours_end' => '08:00',
        'timezone' => 'Asia/Manila',
    ];
    $atNight = new DateTimeImmutable('2026-12-15T14:30:00Z');
    $suite->same('2026-12-16T00:00:00Z', $quiet->nextAllowedAt($atNight, $preferences)->format('Y-m-d\TH:i:s\Z'));
    $beforeEnd = new DateTimeImmutable('2026-12-15T23:00:00Z');
    $suite->same('2026-12-16T00:00:00Z', $quiet->nextAllowedAt($beforeEnd, $preferences)->format('Y-m-d\TH:i:s\Z'));
    $day = new DateTimeImmutable('2026-12-15T04:00:00Z');
    $suite->same('2026-12-15T04:00:00Z', $quiet->nextAllowedAt($day, $preferences)->format('Y-m-d\TH:i:s\Z'));
});

$suite->run('outbound timezone preferences require IANA IDs and form limits retain full outbound fields', function () use ($suite): void {
    $pdo = phase4Database();
    $service = new OutboundService($pdo, new MediaStorage($pdo));
    $suite->throws(static fn () => $service->savePreferences(1, true, '21:00', '08:00', 'EST'));
    $service->savePreferences(1, true, '21:00', '08:00', 'Asia/Manila');
    $suite->same('Asia/Manila', $service->preferences(1)['timezone']);

    $largeRecipients = str_repeat("15551234567\\n", 2_000);
    $largeBody = str_repeat('é', 5_001);
    $request = new Request('POST', '/app/outbound', [], ['recipients' => $largeRecipients, 'body' => $largeBody], [], '', '');
    $suite->same(4_096, strlen($request->postString('recipients')));
    $recipientInput = $request->postString('recipients', '', 20_001);
    $suite->same(20_001, strlen($recipientInput));
    $suite->throws(static fn () => PhoneNumber::parseList($recipientInput, 500));
    $tooLongBody = $request->postString('body', '', 20_001);
    $suite->same($largeBody, $tooLongBody);
    $suite->throws(static fn () => $service->createScheduledMessage(
        1, '15557654321', ['15551234567'], $tooLongBody, null, null, '', $service->preferences(1)
    ));
    $noUpload = new Request('POST', '/app/outbound', [], [], [], '', '');
    $suite->same(null, $noUpload->uploadedFile('attachment'));
    $multipleUploads = new Request('POST', '/app/outbound', [], [], [], '', '', '', false, [
        'attachment' => ['name' => ['a.jpg', 'b.jpg'], 'tmp_name' => ['/tmp/a', '/tmp/b'], 'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_OK]],
    ]);
    $suite->throws(static fn () => $multipleUploads->uploadedFile('attachment'));
    $service->recordConsent(1, '15557654321', '15551234567', 'opted_in', 'web form', 'Permission for Unicode message content.', '192.0.2.20');
    $unicodeQueued = $service->createScheduledMessage(
        1, '15557654321', ['15551234567'], str_repeat('é', 5_000), null, null, '', $service->preferences(1)
    );
    $suite->true((int) $unicodeQueued['id'] > 0);
});

$suite->run('outbound sender assignments and conversation replies remain owner-scoped', function () use ($suite): void {
    $pdo = phase4Database();
    $media = new MediaStorage($pdo);
    $service = new OutboundService($pdo, $media);
    $suite->same(1, count($service->senderNumbers(1)));
    $pdo->exec("INSERT INTO sessions_cache (owner_user_id, ns_domain, session_id, remote, participants, created_at, updated_at)
        VALUES (1, 'example.invalid', 'session.reply-1', '15551234567,15557654322', '15551234567;15557654322', '2026-12-15T00:00:00Z', '2026-12-15T00:00:00Z')");
    $compose = $service->composeFromSession(1, 'session.reply-1');
    $suite->same(['15551234567', '15557654322'], $compose['recipients'] ?? null);
    $suite->same(null, $service->composeFromSession(2, 'session.reply-1'));

    foreach (['15551234567', '15557654322'] as $recipient) {
        $service->recordConsent(1, '15557654321', $recipient, 'opted_in', 'web form', 'User accepted message notifications.', '192.0.2.20');
    }
    $queued = $service->createScheduledMessage(
        1, '15557654321', ['15557654322', '15551234567'], 'Reply to the existing group', null,
        'session.reply-1', '', $service->preferences(1)
    );
    $suite->same('session.reply-1', $pdo->query('SELECT session_id FROM scheduled_messages WHERE id = ' . (int) $queued['id'])->fetchColumn());
    $suite->throws(static fn () => $service->createScheduledMessage(
        1, '15557654321', ['15551234567'], 'Do not change conversation members', null,
        'session.reply-1', '', $service->preferences(1)
    ));
    $suite->throws(static fn () => $service->createScheduledMessage(
        1, '15550000000', ['15551234567'], 'Unassigned sender', null,
        null, '', $service->preferences(1)
    ));

    $pdo->exec("INSERT INTO sms_numbers (ns_number, ns_domain, owner_ns_user, label, active, created_at, updated_at)
        VALUES ('15550009999', 'other.invalid', 'alice', 'Mismatched domain', 1, '2026-12-15T00:00:00Z', '2026-12-15T00:00:00Z')");
    $pdo->exec("INSERT INTO user_numbers (user_id, sms_number_id, assigned_at) VALUES (1, 2, '2026-12-15T00:00:00Z')");
    $suite->same(1, count($service->senderNumbers(1)));
});

$suite->run('worker rechecks quiet hours for queued work and defers until the updated local window ends', function () use ($suite): void {
    $pdo = phase4Database();
    $media = new MediaStorage($pdo);
    $service = new OutboundService($pdo, $media);
    $service->recordConsent(1, '15557654321', '15551234567', 'opted_in', 'web form', 'Permission for a scheduled update.', '192.0.2.20');
    $timezone = new DateTimeZone('Asia/Manila');
    $scheduledLocal = (new DateTimeImmutable('now', $timezone))->modify('+3 minutes')->format('Y-m-d\TH:i');
    $queued = $service->createScheduledMessage(1, '15557654321', ['15551234567'], 'Quiet-hours recheck', null, null, $scheduledLocal, $service->preferences(1));
    $due = new DateTimeImmutable($queued['scheduled_at'], new DateTimeZone('UTC'));
    $dueLocal = $due->setTimezone($timezone);
    $quietStart = $dueLocal->modify('-1 minute')->format('H:i');
    $quietEnd = $dueLocal->modify('+10 minutes')->format('H:i');
    $service->savePreferences(1, true, $quietStart, $quietEnd, 'Asia/Manila');
    $expectedAllowed = (new QuietHours())->nextAllowedAt($due, $service->preferences(1))->format('Y-m-d\TH:i:s\Z');
    $suite->true($expectedAllowed > $due->format('Y-m-d\TH:i:s\Z'));

    $provider = new FakeMessagingProvider();
    $worker = new OutboundWorker($pdo, $provider, $media);
    $deferred = $worker->run(10, $due);
    $suite->same(1, $deferred['deferred']);
    $suite->same(0, count($provider->calls));
    $state = $pdo->prepare('SELECT status, scheduled_at FROM scheduled_messages WHERE id = :id');
    $state->execute([':id' => (int) $queued['id']]);
    $row = $state->fetch();
    $suite->same('queued', $row['status'] ?? null);
    $suite->same($expectedAllowed, $row['scheduled_at'] ?? null);

    $service->savePreferences(1, false, $quietStart, $quietEnd, 'Asia/Manila');
    $sent = $worker->run(10, new DateTimeImmutable($expectedAllowed, new DateTimeZone('UTC')));
    $suite->same(1, $sent['sent']);
    $suite->same(1, count($provider->calls));
});

$suite->run('scheduled group SMS rechecks every recipient opt-out and is idempotent across worker cycles', function () use ($suite): void {
    $outboundPdo = phase4Database();
    $media = new MediaStorage($outboundPdo);
    $service = new OutboundService($outboundPdo, $media);
    $service->recordConsent(1, '15557654321', '15551234567', 'opted_in', 'web form', 'User accepted SMS reminders.', '192.0.2.20');
    $service->recordConsent(1, '15557654321', '15557654322', 'opted_in', 'signed form', 'Signed SMS consent on file.', '192.0.2.20');
    $preferences = $service->preferences(1);
    $queued = $service->createScheduledMessage(
        1, '15557654321', ['15551234567', '15557654322'], 'Group update', null, null, '', $preferences
    );
    $suite->same(2, $queued['recipient_count']);
    $suite->same('sms', $queued['message_type']);
    $suite->throws(static fn () => $service->createScheduledMessage(
        1, '15557654321', ['15559990000'], 'No recorded consent', null, null, '', $preferences
    ));

    $provider = new FakeMessagingProvider();
    $worker = new OutboundWorker($outboundPdo, $provider, $media);
    $due = (new DateTimeImmutable($queued['scheduled_at'], new DateTimeZone('UTC')))->modify('+2 seconds');
    $result = $worker->run(10, $due);
    $suite->same(1, $result['sent']);
    $suite->same(['15551234567', '15557654322'], $provider->calls[0]['payload']['destination'] ?? null);
    $worker->run(10, $due);
    $suite->same(1, count($provider->calls));
    $status = $outboundPdo->query('SELECT status FROM scheduled_messages WHERE id = ' . (int) $queued['id'])->fetchColumn();
    $suite->same('sent', $status);

    $next = $service->createScheduledMessage(1, '15557654321', ['15551234567', '15557654322'], 'Check group opt-out at send time', null, null, '', $preferences);
    $service->recordConsent(1, '15557654321', '15551234567', 'opted_out', 'STOP reply', 'Recipient asked not to receive messages.', '192.0.2.20');
    $late = (new DateTimeImmutable($next['scheduled_at'], new DateTimeZone('UTC')))->modify('+2 seconds');
    $worker->run(10, $late);
    $blocked = $outboundPdo->prepare('SELECT status, last_error_code FROM scheduled_messages WHERE id = :id');
    $blocked->execute([':id' => (int) $next['id']]);
    $row = $blocked->fetch();
    $suite->same('failed', $row['status'] ?? null);
    $suite->same('recipient_opted_out', $row['last_error_code'] ?? null);
    $suite->same(1, count($provider->calls));

    $service->recordConsent(1, '15557654321', '15551234567', 'opted_in', 'web form', 'Fresh permission was recorded.', '192.0.2.20');
    $reopted = $service->createScheduledMessage(1, '15557654321', ['15551234567'], 'Send after fresh opt-in', null, null, '', $preferences);
    $reoptedDue = (new DateTimeImmutable($reopted['scheduled_at'], new DateTimeZone('UTC')))->modify('+2 seconds');
    $worker->run(10, $reoptedDue);
    $suite->same(2, count($provider->calls));
});

$suite->run('campaign sends are throttled per recipient and support pause and resume', function () use ($suite): void {
    $outboundPdo = phase4Database();
    $media = new MediaStorage($outboundPdo);
    $service = new OutboundService($outboundPdo, $media);
    foreach (['15551234567', '15557654322', '15559990000'] as $number) {
        $service->recordConsent(1, '15557654321', $number, 'opted_in', 'web form', 'User accepted SMS notices.', '192.0.2.20');
    }
    $preferences = $service->preferences(1);
    $campaign = $service->createCampaign(
        1, 'Launch notice', '15557654321', ['15551234567', '15557654322'], 'Campaign update', null, '', 30, true, $preferences
    );
    $provider = new FakeMessagingProvider();
    $worker = new OutboundWorker($outboundPdo, $provider, $media);
    $firstDue = (new DateTimeImmutable($campaign['scheduled_at'], new DateTimeZone('UTC')))->modify('+2 seconds');
    $first = $worker->run(10, $firstDue);
    $suite->same(1, $first['sent']);
    $suite->same(1, count($provider->calls));
    $worker->run(10, $firstDue);
    $suite->same(1, count($provider->calls));
    $service->recordConsent(1, '15557654321', '15557654322', 'opted_out', 'STOP reply', 'Recipient asked not to receive messages.', '192.0.2.20');
    $secondDue = $firstDue->modify('+2 seconds');
    $second = $worker->run(10, $secondDue);
    $suite->same(1, $second['failed']);
    $suite->same(1, count($provider->calls));
    $recipientStatuses = $outboundPdo->query('SELECT status FROM campaign_recipients WHERE campaign_id = ' . (int) $campaign['id'] . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    $suite->same(['sent', 'opted_out'], $recipientStatuses);
    $campaignStatus = $outboundPdo->query('SELECT status FROM campaigns WHERE id = ' . (int) $campaign['id'])->fetchColumn();
    $suite->same('completed', $campaignStatus);

    $paused = $service->createCampaign(1, 'Paused example', '15557654321', ['15559990000'], 'Hold', null, '', 60, true, $preferences);
    $service->controlCampaign(1, (int) $paused['id'], 'pause');
    $pausedDue = (new DateTimeImmutable($paused['scheduled_at'], new DateTimeZone('UTC')))->modify('+3 seconds');
    $before = count($provider->calls);
    $worker->run(10, $pausedDue);
    $suite->same($before, count($provider->calls));
    $inFlightToken = 'paused-campaign-claim';
    $claimCampaign = $outboundPdo->prepare('UPDATE campaigns SET claim_token = :token WHERE id = :id');
    $claimCampaign->execute([':token' => $inFlightToken, ':id' => (int) $paused['id']]);
    $claimRecipient = $outboundPdo->prepare("UPDATE campaign_recipients SET status = 'sending', claim_token = :token, claimed_at = :now WHERE campaign_id = :id");
    $claimRecipient->execute([':token' => $inFlightToken, ':now' => gmdate('Y-m-d\\TH:i:s\\Z'), ':id' => (int) $paused['id']]);
    $suite->throws(static fn () => $service->controlCampaign(1, (int) $paused['id'], 'resume'));
    $outboundPdo->prepare("UPDATE campaign_recipients SET status = 'queued', claim_token = NULL, claimed_at = NULL WHERE campaign_id = :id")
        ->execute([':id' => (int) $paused['id']]);
    $outboundPdo->prepare('UPDATE campaigns SET claim_token = NULL WHERE id = :id')->execute([':id' => (int) $paused['id']]);
    $service->controlCampaign(1, (int) $paused['id'], 'resume');
    $resumeDue = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+3 seconds');
    $worker->run(10, $resumeDue);
    $suite->same($before + 1, count($provider->calls));
});

$suite->run('safe 429 retries are bounded while ambiguous sends require an explicit human retry', function () use ($suite): void {
    $outboundPdo = phase4Database();
    $media = new MediaStorage($outboundPdo);
    $service = new OutboundService($outboundPdo, $media);
    $service->recordConsent(1, '15557654321', '15551234567', 'opted_in', 'web form', 'Permission recorded from the form.', '192.0.2.20');
    $preferences = $service->preferences(1);
    $retry = $service->createScheduledMessage(1, '15557654321', ['15551234567'], 'Retry after rate limit', null, null, '', $preferences);
    $provider = new FakeMessagingProvider();
    $provider->sendOutcomes = [new NetSapiensException('rate_limited', 429, true)];
    $worker = new OutboundWorker($outboundPdo, $provider, $media);
    $due = (new DateTimeImmutable($retry['scheduled_at'], new DateTimeZone('UTC')))->modify('+2 seconds');
    $first = $worker->run(10, $due);
    $suite->same(1, $first['retried']);
    $retryAt = $outboundPdo->query('SELECT scheduled_at FROM scheduled_messages WHERE id = ' . (int) $retry['id'])->fetchColumn();
    $suite->true(is_string($retryAt) && $retryAt > $due->format('Y-m-d\TH:i:s\Z'));
    $worker->run(10, new DateTimeImmutable((string) $retryAt, new DateTimeZone('UTC')));
    $suite->same(2, count($provider->calls));
    $suite->same('sent', $outboundPdo->query('SELECT status FROM scheduled_messages WHERE id = ' . (int) $retry['id'])->fetchColumn());

    $bounded = $service->createScheduledMessage(1, '15557654321', ['15551234567'], 'Bounded rate limit retries', null, null, '', $preferences);
    $provider->sendOutcomes = array_map(
        static fn (int $_): NetSapiensException => new NetSapiensException('rate_limited', 429, true),
        range(1, 5)
    );
    $boundedNow = (new DateTimeImmutable($bounded['scheduled_at'], new DateTimeZone('UTC')))->modify('+2 seconds');
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $worker->run(10, $boundedNow);
        $boundedState = $outboundPdo->prepare('SELECT status, attempts, last_error_code, scheduled_at FROM scheduled_messages WHERE id = :id');
        $boundedState->execute([':id' => (int) $bounded['id']]);
        $row = $boundedState->fetch();
        $suite->same($attempt, (int) ($row['attempts'] ?? 0));
        if ($attempt < 5) {
            $suite->same('queued', $row['status'] ?? null);
            $boundedNow = new DateTimeImmutable((string) $row['scheduled_at'], new DateTimeZone('UTC'));
        } else {
            $suite->same('failed', $row['status'] ?? null);
            $suite->same('rate_limited', $row['last_error_code'] ?? null);
        }
    }

    $uncertain = $service->createScheduledMessage(1, '15557654321', ['15551234567'], 'Ambiguous response', null, null, '', $preferences);
    $provider->sendOutcomes = [new NetSapiensException('transport_error', null, true)];
    $uncertainDue = (new DateTimeImmutable($uncertain['scheduled_at'], new DateTimeZone('UTC')))->modify('+2 seconds');
    $worker->run(10, $uncertainDue);
    $suite->same('delivery_uncertain', $outboundPdo->query('SELECT last_error_code FROM scheduled_messages WHERE id = ' . (int) $uncertain['id'])->fetchColumn());
    $sentBefore = count($provider->calls);
    $worker->run(10, $uncertainDue->modify('+1 second'));
    $suite->same($sentBefore, count($provider->calls));
    $suite->throws(static fn () => $service->controlScheduledMessage(1, (int) $uncertain['id'], 'retry_uncertain', false));
    $service->controlScheduledMessage(1, (int) $uncertain['id'], 'retry_uncertain', true);
    $worker->run(10, (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+3 seconds'));
    $suite->same($sentBefore + 1, count($provider->calls));
});

$suite->run('stale scheduled and campaign claims become uncertain without automatic replay', function () use ($suite): void {
    $pdo = phase4Database();
    $media = new MediaStorage($pdo);
    $service = new OutboundService($pdo, $media);
    foreach (['15551234567', '15557654322'] as $recipient) {
        $service->recordConsent(1, '15557654321', $recipient, 'opted_in', 'web form', 'Permission for queue delivery.', '192.0.2.20');
    }
    $preferences = $service->preferences(1);
    $scheduled = $service->createScheduledMessage(1, '15557654321', ['15551234567'], 'Worker interruption check', null, null, '', $preferences);
    $campaign = $service->createCampaign(1, 'Worker interruption check', '15557654321', ['15557654322'], 'Campaign interruption check', null, '', 60, true, $preferences);
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $staleAt = $now->modify('-11 minutes')->format('Y-m-d\TH:i:s\Z');
    $claim = $pdo->prepare("UPDATE scheduled_messages SET status = 'claimed', attempts = 1, claimed_at = :stale, claim_token = 'scheduled-claim' WHERE id = :id");
    $claim->execute([':stale' => $staleAt, ':id' => (int) $scheduled['id']]);
    $campaignClaim = $pdo->prepare("UPDATE campaigns SET status = 'running', claim_token = 'campaign-claim' WHERE id = :id");
    $campaignClaim->execute([':id' => (int) $campaign['id']]);
    $recipientClaim = $pdo->prepare("UPDATE campaign_recipients SET status = 'sending', attempts = 1, claimed_at = :stale, claim_token = 'campaign-claim' WHERE campaign_id = :id");
    $recipientClaim->execute([':stale' => $staleAt, ':id' => (int) $campaign['id']]);

    $provider = new FakeMessagingProvider();
    $worker = new OutboundWorker($pdo, $provider, $media);
    $worker->run(10, $now);
    $scheduledState = $pdo->query('SELECT status, last_error_code FROM scheduled_messages WHERE id = ' . (int) $scheduled['id'])->fetch();
    $suite->same('failed', $scheduledState['status'] ?? null);
    $suite->same('delivery_uncertain', $scheduledState['last_error_code'] ?? null);
    $recipientState = $pdo->query('SELECT status, last_error_code FROM campaign_recipients WHERE campaign_id = ' . (int) $campaign['id'])->fetch();
    $suite->same('failed', $recipientState['status'] ?? null);
    $suite->same('delivery_uncertain', $recipientState['last_error_code'] ?? null);
    $suite->same('paused', $pdo->query('SELECT status FROM campaigns WHERE id = ' . (int) $campaign['id'])->fetchColumn());
    $suite->same([], $provider->calls);
});

$suite->run('uploaded images are re-encoded privately and previews are owner-scoped', function () use ($suite): void {
    $imagePdo = phase4Database();
    $media = new MediaStorage($imagePdo);
    $temporary = tempnam(sys_get_temp_dir(), 'smsapp-image-');
    if (!is_string($temporary)) {
        throw new RuntimeException('Temporary test image could not be created.');
    }
    if (!function_exists('getimagesizefromstring') || !function_exists('imagecreatefromstring')
        || !function_exists('imagecreatetruecolor') || !function_exists('imagecolorallocate')
        || !function_exists('imagefilledrectangle') || !function_exists('imagecopyresampled')
        || !function_exists('imagejpeg')) {
        file_put_contents($temporary, 'not an image');
        try {
            $media->storeUploaded(1, ['name' => 'test.png', 'tmp_name' => $temporary, 'error' => UPLOAD_ERR_OK]);
        } catch (Throwable $exception) {
            $suite->true($exception instanceof SmsApp\Support\HttpException && $exception->status === 503);
            @unlink($temporary);
            return;
        }
        @unlink($temporary);
        throw new RuntimeException('Image processing should be unavailable without GD.');
    }
    $source = imagecreatetruecolor(640, 480);
    $background = imagecolorallocate($source, 24, 89, 209);
    imagefilledrectangle($source, 0, 0, 639, 479, $background);
    imagejpeg($source, $temporary, 90);
    unset($source);
    $record = $media->storeUploaded(1, ['name' => 'phase4-test.jpg', 'tmp_name' => $temporary, 'error' => UPLOAD_ERR_OK]);
    @unlink($temporary);
    $suite->true(is_array($record) && (int) $record['id'] > 0);
    $suite->same('image/jpeg', $record['mime_type'] ?? null);
    $suite->true((int) ($record['compressed_size'] ?? 0) > 0 && (int) $record['compressed_size'] <= 2_500_000);
    $preview = $media->preview(1, (int) $record['id']);
    $suite->same('image/jpeg', $preview['mime_type'] ?? null);
    $suite->true(str_starts_with((string) ($preview['bytes'] ?? ''), "\xFF\xD8"));
    $attachment = $media->attachmentForSend(1, (int) $record['id']);
    $suite->same('image/jpeg', $attachment['mime_type'] ?? null);
    $suite->same(null, $media->preview(2, (int) $record['id']));
    $paths = $imagePdo->query('SELECT original_path, compressed_path, thumbnail_path FROM media WHERE id = ' . (int) $record['id'])->fetch();
    $suite->true(is_array($paths) && str_starts_with((string) $paths['original_path'], 'storage/media/1/'));

    $service = new OutboundService($imagePdo, $media);
    $service->recordConsent(1, '15557654321', '15551234567', 'opted_in', 'web form', 'Permission for MMS image updates.', '192.0.2.20');
    $queued = $service->createScheduledMessage(1, '15557654321', ['15551234567'], 'Image update', (int) $record['id'], null, '', $service->preferences(1));
    $provider = new FakeMessagingProvider();
    $worker = new OutboundWorker($imagePdo, $provider, $media);
    $due = (new DateTimeImmutable($queued['scheduled_at'], new DateTimeZone('UTC')))->modify('+2 seconds');
    $result = $worker->run(10, $due);
    $suite->same(1, $result['sent']);
    $payload = $provider->calls[0]['payload'] ?? [];
    $suite->same('mms', $payload['type'] ?? null);
    $suite->same('image/jpeg', $payload['mime-type'] ?? null);
    $decoded = base64_decode((string) ($payload['data'] ?? ''), true);
    $suite->same($attachment['bytes'] ?? null, $decoded);
    $suite->same(strlen((string) $decoded), $payload['size'] ?? null);
    $media->removeIfUnattached(1, (int) $record['id']);
    $suite->same(1, (int) $imagePdo->query('SELECT COUNT(*) FROM media WHERE id = ' . (int) $record['id'])->fetchColumn());
    $deleteMessage = $imagePdo->prepare('DELETE FROM scheduled_messages WHERE id = :id');
    $deleteMessage->execute([':id' => (int) $queued['id']]);
    $media->removeIfUnattached(1, (int) $record['id']);
    $suite->same(0, (int) $imagePdo->query('SELECT COUNT(*) FROM media WHERE id = ' . (int) $record['id'])->fetchColumn());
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
        'app_name' => 'SMSApp', 'timezone' => 'Asia/Manila', 'public_url' => 'https://sms.example.invalid/smsapp', 'base_url' => 'https://pbx.example.invalid',
        'api_version_path' => '/ns-api/v2', 'auth_mode' => 'api_key', 'verify_tls' => '1',
        'connect_timeout' => '5', 'request_timeout' => '20', 'rate_limit_per_minute' => '60',
        'api_key' => '', 'client_secret' => '', 'password' => '', 'client_id' => '',
        'username' => '', 'default_domain' => '', 'reseller' => '',
    ];
    $result = (new SettingsValidator())->validate($input, $current);
    $suite->same([], $result['errors']);
    $suite->same('keep-this-key', $result['settings']['netsapiens']['api_key']);
    $suite->same('https://sms.example.invalid/smsapp', $result['settings']['app']['public_url']);
    $suite->true(in_array('app.timezone', $result['changed'], true));
    $invalidPublicUrl = (new SettingsValidator())->validate(array_replace($input, ['public_url' => 'http://sms.example.invalid']), $current);
    $suite->true(in_array('Enter the canonical public HTTPS app URL without credentials, query, or fragment.', $invalidPublicUrl['errors'], true));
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

$suite->run('NetSapiens subscription and session/message API calls use scoped v2 routes', function () use ($suite): void {
    $tempFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'smsapp-test-' . bin2hex(random_bytes(6)) . '.enc';
    $repository = new SettingsRepository($tempFile, new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $settings = SettingsRepository::defaults();
    $settings['netsapiens']['base_url'] = 'https://pbx.example.invalid';
    $settings['netsapiens']['api_key'] = 'test-api-key';
    $repository->save($settings);
    $transport = new FakeHttpTransport(static function (string $method, string $url, array $headers, ?string $body): HttpResponse {
        if ($method === 'GET' && str_contains($url, '/subscriptions?')) {
            return new HttpResponse(200, [], '[]');
        }
        if ($method === 'POST' && str_ends_with($url, '/subscriptions')) {
            return new HttpResponse(200, [], '{"id":"subscription-client","model":"message"}');
        }
        if ($method === 'GET' && str_ends_with($url, '/subscriptions/subscription-client')) {
            return new HttpResponse(200, [], '{"id":"subscription-client","status":"active"}');
        }
        if ($method === 'PUT' && str_ends_with($url, '/subscriptions/subscription-client')) {
            return new HttpResponse(200, [], '{"id":"subscription-client","status":"active"}');
        }
        if ($method === 'DELETE' && str_ends_with($url, '/subscriptions/subscription-client')) {
            return new HttpResponse(204, [], '');
        }
        if ($method === 'GET' && str_contains($url, '/domains/example.invalid/users/alice/messagesessions?')) {
            return new HttpResponse(200, [], '[{"messagesession-id":"session-client"}]');
        }
        if ($method === 'GET' && str_contains($url, '/messagesessions/session-client/messages?')) {
            return new HttpResponse(200, [], '[{"id":"message-client"}]');
        }
        if ($method === 'POST' && str_ends_with($url, '/domains/example.invalid/users/alice/messages')) {
            return new HttpResponse(200, [], '{"code":202,"message":"Accepted","messagesession-id":"created-session"}');
        }
        if ($method === 'POST' && str_contains($url, '/domains/example.invalid/users/alice/messagesessions/')) {
            return new HttpResponse(202, [], '{"code":202,"message":"Accepted"}');
        }
        return new HttpResponse(404, [], '{}');
    });
    $client = new NetSapiensClient($repository, $transport, new MemoryTokenCache(), new NoopRateLimiter(), new Logger(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'smsapp-test.log'));
    $suite->same([], $client->listSubscriptions(1, 5));
    $created = $client->createSubscription(['model' => 'message', 'domain' => 'example.invalid', 'user' => 'alice']);
    $suite->same('subscription-client', $created['id'] ?? null);
    $suite->same('active', $client->getSubscription('subscription-client')['status'] ?? null);
    $suite->same('active', $client->updateSubscription('subscription-client', ['preferred-server' => 'core.example.invalid'])['status'] ?? null);
    $suite->same([], $client->deleteSubscription('subscription-client'));
    $sessions = $client->listMessageSessions('example.invalid', 'alice', 20);
    $suite->same('session-client', $sessions[0]['messagesession-id'] ?? null);
    $messages = $client->listMessages('example.invalid', 'alice', 'session-client', 8);
    $suite->same('message-client', $messages[0]['id'] ?? null);
    $payload = ['type' => 'sms', 'message' => 'hello', 'destination' => '15551234567', 'from-number' => '15557654321'];
    $createdMessage = $client->sendMessage('example.invalid', 'alice', null, $payload);
    $suite->same('created-session', $createdMessage['messagesession-id'] ?? null);
    $sessionId = 'session-id-with-hyphens';
    $accepted = $client->sendMessage('example.invalid', 'alice', $sessionId, $payload);
    $suite->same(202, $accepted['code'] ?? null);
    $groupMmsPayload = [
        'type' => 'mms', 'message' => 'group image update', 'destination' => ['15551234567', '15557654322'],
        'from-number' => '15557654321', 'data' => base64_encode('jpeg'), 'mime-type' => 'image/jpeg', 'size' => 4,
    ];
    $client->sendMessage('example.invalid', 'alice', null, $groupMmsPayload);
    $suite->true(str_contains($transport->requests[0]['url'], '/subscriptions?start=1&limit=5'));
    $suite->same('POST', $transport->requests[1]['method']);
    $suite->same('PUT', $transport->requests[3]['method']);
    $suite->same('DELETE', $transport->requests[4]['method']);
    $suite->true(str_contains($transport->requests[5]['url'], '/domains/example.invalid/users/alice/messagesessions?limit=20'));
    $suite->true(str_contains($transport->requests[6]['url'], '/messagesessions/session-client/messages?limit=8'));
    $suite->same('POST', $transport->requests[7]['method']);
    $suite->true(str_ends_with($transport->requests[7]['url'], '/domains/example.invalid/users/alice/messages'));
    $suite->true(str_ends_with($transport->requests[8]['url'], '/messagesessions/' . $sessionId . '/messages'));
    $sendPayload = json_decode((string) $transport->requests[8]['body'], true);
    $suite->same('sms', $sendPayload['type'] ?? null);
    $suite->true(str_ends_with($transport->requests[9]['url'], '/domains/example.invalid/users/alice/messages'));
    $groupPayload = json_decode((string) $transport->requests[9]['body'], true);
    $suite->same(['15551234567', '15557654322'], $groupPayload['destination'] ?? null);
    $suite->same('image/jpeg', $groupPayload['mime-type'] ?? null);
    $suite->same(4, $groupPayload['size'] ?? null);
    $suite->throws(static fn () => $client->sendMessage('example.invalid', 'alice', 'bad/session-id', $payload));
    $suite->throws(static fn () => $client->getSubscription('../bad'));
    @unlink($tempFile);
});

$suite->run('outbound provider POSTs are never replayed after an ambiguous server response', function () use ($suite): void {
    $tempFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'smsapp-test-' . bin2hex(random_bytes(6)) . '.enc';
    $repository = new SettingsRepository($tempFile, new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $settings = SettingsRepository::defaults();
    $settings['netsapiens']['base_url'] = 'https://pbx.example.invalid';
    $settings['netsapiens']['api_key'] = 'test-api-key';
    $repository->save($settings);
    $transport = new FakeHttpTransport(static fn (): HttpResponse => new HttpResponse(503, [], '{"error":"temporary"}'));
    $client = new NetSapiensClient($repository, $transport, new MemoryTokenCache(), new NoopRateLimiter(), new Logger(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'smsapp-test.log'));
    $suite->throws(static fn () => $client->sendMessage('example.invalid', 'alice', null, [
        'type' => 'sms', 'message' => 'do not replay', 'destination' => '15551234567', 'from-number' => '15557654321',
    ]));
    $suite->same(1, count($transport->requests));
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

$suite->run('secret-path webhook verifies correlation ID, encrypts events, deduplicates and updates status', function () use ($pdo, $suite): void {
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $link = $pdo->prepare(
        'INSERT INTO user_ns_links (user_id, ns_user, ns_domain, timezone, created_at, updated_at)
         VALUES (1, \'alice\', \'example.invalid\', \'UTC\', :created_at, :updated_at)
         ON CONFLICT(user_id) DO UPDATE SET ns_user = excluded.ns_user, ns_domain = excluded.ns_domain, updated_at = excluded.updated_at'
    );
    $link->execute([':created_at' => $now, ':updated_at' => $now]);
    $crypto = new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    $messageSecret = str_repeat('a', 64);
    $sessionSecret = str_repeat('b', 64);
    $messageSubscription = insertPhase2Subscription($pdo, $crypto, 1, 'message', 'phase2-message-sub', $messageSecret);
    $sessionSubscription = insertPhase2Subscription($pdo, $crypto, 1, 'messagesession', 'phase2-session-sub', $sessionSecret);
    $processor = new WebhookEventProcessor($pdo, $crypto);
    $controller = new WebhookController($pdo, $processor);
    $messageEvent = [
        'id' => 'phase2-message-1', 'messagesession-id' => 'phase2-session-1',
        'domain' => 'example.invalid', 'user' => 'alice', 'type' => 'mms', 'direction' => 'term',
        'text' => 'private inbound image text', 'status' => 'sending', 'from-number' => '15551234567',
        'terminating-number' => '15557654321', 'timestamp' => '2026-12-15 09:30:00',
        'media-type' => 'image/jpeg', 'media-size' => 1234,
    ];
    $request = phase2WebhookRequest($messageSecret, 'phase2-message-sub', [$messageEvent]);
    $suite->same(202, $controller->receive($request, ['secret' => $messageSecret])->status);
    $suite->same(202, $controller->receive($request, ['secret' => $messageSecret])->status);
    $storedPayload = $pdo->query("SELECT payload_ciphertext FROM webhook_events WHERE model = 'message' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $suite->true(is_string($storedPayload) && !str_contains($storedPayload, 'private inbound image text'));

    $statusEvent = ['id' => 'phase2-message-1', 'messagesession-id' => 'phase2-session-1', 'domain' => 'example.invalid', 'user' => 'alice', 'type' => 'mms', 'status' => 'delivered', 'timestamp' => '2026-12-15 09:30:00'];
    $suite->same(202, $controller->receive(phase2WebhookRequest($messageSecret, 'phase2-message-sub', [$statusEvent]), ['secret' => $messageSecret])->status);
    $messageQuery = $pdo->prepare('SELECT direction, type, status, text, media_type FROM messages WHERE ns_message_id = :id');
    $messageQuery->execute([':id' => 'phase2-message-1']);
    $message = $messageQuery->fetch();
    $suite->same('inbound', $message['direction'] ?? null);
    $suite->same('mms', $message['type'] ?? null);
    $suite->same('delivered', $message['status'] ?? null);
    $suite->same('private inbound image text', $message['text'] ?? null);
    $suite->same('image/jpeg', $message['media_type'] ?? null);
    $count = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE ns_message_id = :id');
    $count->execute([':id' => 'phase2-message-1']);
    $suite->same(1, (int) $count->fetchColumn());

    $outboundEvent = array_replace($messageEvent, [
        'id' => 'phase2-outbound-message-1',
        'direction' => 'orig',
        'from-user-id' => 'alice',
        'text' => 'private outbound image text',
        'status' => 'sent',
        'timestamp' => '2026-12-15 09:31:00',
    ]);
    $controller->receive(phase2WebhookRequest($messageSecret, 'phase2-message-sub', [$outboundEvent]), ['secret' => $messageSecret]);
    $outboundStatusEvent = [
        'id' => 'phase2-outbound-message-1', 'messagesession-id' => 'phase2-session-1',
        'domain' => 'example.invalid', 'user' => 'alice', 'status' => 'delivered',
        'timestamp' => '2026-12-15 09:32:00',
    ];
    $controller->receive(phase2WebhookRequest($messageSecret, 'phase2-message-sub', [$outboundStatusEvent]), ['secret' => $messageSecret]);
    $outboundQuery = $pdo->prepare('SELECT direction, type, status, text, media_type FROM messages WHERE ns_message_id = :id');
    $outboundQuery->execute([':id' => 'phase2-outbound-message-1']);
    $outboundMessage = $outboundQuery->fetch();
    $suite->same('outbound', $outboundMessage['direction'] ?? null);
    $suite->same('mms', $outboundMessage['type'] ?? null);
    $suite->same('delivered', $outboundMessage['status'] ?? null);
    $suite->same('private outbound image text', $outboundMessage['text'] ?? null);
    $suite->same('image/jpeg', $outboundMessage['media_type'] ?? null);

    $sessionEvent = ['messagesession-id' => 'phase2-session-1', 'domain' => 'example.invalid', 'user' => 'alice', 'messagesession-last-timestamp' => '2026-12-15 09:33:00', 'messagesession-last-status' => 'read'];
    $controller->receive(phase2WebhookRequest($sessionSecret, 'phase2-session-sub', [$sessionEvent]), ['secret' => $sessionSecret]);
    $sessionEvent['messagesession-last-status'] = 'unread';
    $controller->receive(phase2WebhookRequest($sessionSecret, 'phase2-session-sub', [$sessionEvent]), ['secret' => $sessionSecret]);
    $statusQuery = $pdo->prepare('SELECT last_status, local_read_status, remote_deleted_at FROM sessions_cache WHERE owner_user_id = 1 AND session_id = :id');
    $statusQuery->execute([':id' => 'phase2-session-1']);
    $sessionRow = $statusQuery->fetch();
    $suite->same('unread', $sessionRow['last_status'] ?? null);
    $suite->same(null, $sessionRow['local_read_status'] ?? null);
    (new InboxService($pdo))->setReadStatus(1, 'phase2-session-1', false);
    $statusQuery->execute([':id' => 'phase2-session-1']);
    $localOverride = $statusQuery->fetch();
    $suite->same('unread', $localOverride['last_status'] ?? null);
    $suite->same('read', $localOverride['local_read_status'] ?? null);
    $sessionEvent['messagesession-last-timestamp'] = '2026-12-15 09:32:00';
    $controller->receive(phase2WebhookRequest($sessionSecret, 'phase2-session-sub', [$sessionEvent]), ['secret' => $sessionSecret]);
    $statusQuery->execute([':id' => 'phase2-session-1']);
    $staleProvider = $statusQuery->fetch();
    $suite->same('read', $staleProvider['local_read_status'] ?? null);
    $sessionEvent['messagesession-last-timestamp'] = '2026-12-15 09:34:00';
    $controller->receive(phase2WebhookRequest($sessionSecret, 'phase2-session-sub', [$sessionEvent]), ['secret' => $sessionSecret]);
    $statusQuery->execute([':id' => 'phase2-session-1']);
    $providerOverride = $statusQuery->fetch();
    $suite->same('unread', $providerOverride['last_status'] ?? null);
    $suite->same(null, $providerOverride['local_read_status'] ?? null);

    $deleteEvent = ['messagesession-id' => 'phase2-session-1', 'domain' => 'example.invalid', 'user' => 'alice', 'remove' => 'yes'];
    $controller->receive(phase2WebhookRequest($sessionSecret, 'phase2-session-sub', [$deleteEvent]), ['secret' => $sessionSecret]);
    $statusQuery->execute([':id' => 'phase2-session-1']);
    $suite->true(is_string($statusQuery->fetch()['remote_deleted_at'] ?? null));
    $suite->throws(static fn () => $controller->receive(phase2WebhookRequest($messageSecret, 'phase2-message-sub', [], 'wrong-correlation-id'), ['secret' => $messageSecret]));
    $expire = $pdo->prepare('UPDATE ns_subscriptions SET expires_at = :expires_at WHERE id = :id');
    $expire->execute([':expires_at' => '2000-01-01 00:00:00', ':id' => (int) $messageSubscription['id']]);
    $suite->throws(static fn () => $controller->receive(phase2WebhookRequest($messageSecret, 'phase2-message-sub', []), ['secret' => $messageSecret]));
    $expiredStatus = $pdo->prepare('SELECT status FROM ns_subscriptions WHERE id = :id');
    $expiredStatus->execute([':id' => (int) $messageSubscription['id']]);
    $suite->same('expired', $expiredStatus->fetchColumn());
    $cleanup = $pdo->prepare('DELETE FROM ns_subscriptions WHERE id = :id');
    $cleanup->execute([':id' => (int) $sessionSubscription['id']]);
});

$suite->run('router keeps CSRF on browser POST routes and permits only explicit webhook ingress', function () use ($suite): void {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $_SESSION = [];
    $router = new Router(new Csrf());
    $router->post('/browser-change', static fn (): Response => Response::json(['ok' => true]));
    $router->postWebhook('/webhooks/{secret}', static fn (Request $request, array $params): Response => Response::json(['secret' => $params['secret']]));
    $suite->throws(static fn () => $router->dispatch(new Request('POST', '/browser-change', [], [], [], '192.0.2.1', 'test')));
    $response = $router->dispatch(new Request('POST', '/webhooks/only-machine-ingress', [], [], [], '192.0.2.1', 'test'));
    $suite->same(200, $response->status);
    session_write_close();
});

$suite->run('subscription manager creates, verifies, updates and deletes encrypted scoped callbacks', function () use ($pdo, $suite): void {
    $tempFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'smsapp-settings-' . bin2hex(random_bytes(6)) . '.enc';
    $crypto = new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    $repository = new SettingsRepository($tempFile, $crypto);
    $settings = SettingsRepository::defaults();
    $settings['app']['public_url'] = 'https://sms.example.invalid/smsapp';
    $settings['netsapiens']['auth_mode'] = 'oauth';
    $repository->save($settings);
    $provider = new FakeMessagingProvider();
    $provider->omitCreatedSubscriptionExpiry = true;
    $manager = new SubscriptionManager($pdo, $crypto, $repository, $provider);
    $subscription = $manager->create(1, 'messagesession', ['ns_user' => 'alice', 'ns_domain' => 'example.invalid']);
    $suite->same('messagesession', $subscription['model'] ?? null);
    $suite->same('alice', $subscription['subscription_user'] ?? null);
    $secretCiphertext = (string) ($subscription['callback_secret_ciphertext'] ?? '');
    $suite->true($secretCiphertext !== '' && !preg_match('/^[a-f0-9]{64}$/D', $secretCiphertext));
    $createCall = $provider->calls[0] ?? [];
    $payload = $createCall['payload'] ?? [];
    $suite->same('alice', $payload['user'] ?? null);
    $suite->same('example.invalid', $payload['domain'] ?? null);
    $suite->true(str_starts_with((string) ($payload['post-url'] ?? ''), 'https://sms.example.invalid/smsapp/webhooks/'));
    $suite->true(is_string($payload['subscription-expires-datetime'] ?? null));
    $suite->same($payload['subscription-expires-datetime'], $subscription['expires_at'] ?? null);
    $verified = $manager->verify(1, (int) $subscription['id']);
    $suite->same('active', $verified['status'] ?? null);
    $updated = $manager->update(1, (int) $subscription['id'], 'core1.example.invalid');
    $suite->same('core1.example.invalid', $updated['preferred_server'] ?? null);
    $suite->same('updateSubscription', $provider->calls[2]['operation'] ?? null);
    $manager->delete(1, (int) $subscription['id']);
    $suite->same(1, count($manager->listForOwner(1)));
    $suite->same('deleteSubscription', $provider->calls[3]['operation'] ?? null);
    @unlink($tempFile);
});

$suite->run('reconciliation repairs missed session and message events from provider snapshots', function () use ($pdo, $suite): void {
    $provider = new FakeMessagingProvider();
    $provider->messageSessions = [[
        'messagesession-id' => 'phase2-reconcile-session', 'domain' => 'example.invalid', 'user' => 'alice',
        'messagesession-remote' => '15550001111', 'messagesession-last-timestamp' => '2026-12-15 08:00:00',
        'messagesession-last-status' => 'unread', 'messagesession-last-message' => 'recovered message',
        'messagesession-last-type' => 'mms',
    ]];
    $provider->messagesBySession['phase2-reconcile-session'] = [[
        'id' => 'phase2-reconcile-message', 'messagesession-id' => 'phase2-reconcile-session',
        'domain' => 'example.invalid', 'user' => 'alice', 'type' => 'mms', 'direction' => 'term',
        'timestamp' => '2026-12-15 08:00:00', 'text' => 'recovered from provider reconciliation',
        'status' => 'delivered', 'from-number' => '15550001111', 'media-type' => 'image/png', 'media-size' => 88,
    ]];
    $crypto = new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    $processor = new WebhookEventProcessor($pdo, $crypto);
    $result = (new MessageSyncService($pdo, $provider, $processor))->reconcile(1);
    $suite->same(1, $result['sessions']);
    $suite->same(1, $result['messages']);
    $sessionQuery = $pdo->prepare('SELECT last_status FROM sessions_cache WHERE owner_user_id = 1 AND session_id = :id');
    $sessionQuery->execute([':id' => 'phase2-reconcile-session']);
    $suite->same('unread', $sessionQuery->fetchColumn());
    $messageQuery = $pdo->prepare('SELECT direction, status, text, source FROM messages WHERE ns_message_id = :id');
    $messageQuery->execute([':id' => 'phase2-reconcile-message']);
    $message = $messageQuery->fetch();
    $suite->same('inbound', $message['direction'] ?? null);
    $suite->same('delivered', $message['status'] ?? null);
    $suite->same('reconcile', $message['source'] ?? null);
    $suite->same('recovered from provider reconciliation', $message['text'] ?? null);
    $suite->true(count($provider->calls) >= 2);
});

$suite->run('Phase 5 classifies reserved keywords and webhook retries produce one compliance action', function () use ($suite): void {
    $database = phase4Database();
    $automation = new InboundAutomationService($database);
    foreach (['STOP', 'STOPALL', 'UNSUBSCRIBE', 'CANCEL', 'END', 'QUIT'] as $keyword) {
        $suite->same('stop', $automation->classifyKeyword('  ' . strtolower($keyword) . '!!!'));
    }
    foreach (['START', 'UNSTOP'] as $keyword) {
        $suite->same('start', $automation->classifyKeyword($keyword . ' please'));
    }
    foreach (['HELP', 'INFO'] as $keyword) {
        $suite->same('help', $automation->classifyKeyword($keyword . '?'));
    }
    $suite->same(null, $automation->classifyKeyword('please stop'));

    $outbound = new OutboundService($database, new MediaStorage($database));
    $outbound->recordConsent(1, '15557654321', '15551234567', 'opted_in', 'web form', 'Permission for service messages.', '192.0.2.20');
    $queuedOutbound = $outbound->createScheduledMessage(
        1, '15557654321', ['15551234567'], 'Pre-existing queued message', null, null, '', $outbound->preferences(1)
    );

    $crypto = new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    $subscription = insertPhase2Subscription($database, $crypto, 1, 'message', 'phase5-compliance-sub', 'phase5-compliance-secret');
    $processor = new WebhookEventProcessor($database, $crypto);
    $base = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $stopTime = $base->modify('+2 seconds')->format('Y-m-d\\TH:i:s\\Z');
    $event = [
        'id' => 'phase5-stop-message',
        'messagesession-id' => 'phase5-stop-session',
        'domain' => 'example.invalid',
        'user' => 'alice',
        'direction' => 'inbound',
        'type' => 'sms',
        'text' => '  sToP!!!',
        'from-number' => '15551234567',
        'terminating-number' => '15557654321',
        'timestamp' => $stopTime,
    ];
    $first = $processor->enqueueBatch($subscription, [$event]);
    $suite->same(1, $first['accepted']);
    $processed = $processor->processPending(1, 10);
    $suite->same(1, $processed['processed']);
    $state = $outbound->consentState(1, '15557654321', '15551234567');
    $suite->same('opted_out', $state['status']);
    $suite->same(false, $state['opted_in']);

    $cancelledQuery = $database->prepare('SELECT status, last_error_code FROM scheduled_messages WHERE id = :id');
    $cancelledQuery->execute([':id' => (int) $queuedOutbound['id']]);
    $cancelled = $cancelledQuery->fetch(PDO::FETCH_ASSOC);
    $suite->same('cancelled', $cancelled['status'] ?? null);
    $suite->same('recipient_opted_out', $cancelled['last_error_code'] ?? null);

    $eventQuery = $database->prepare('SELECT id, event_kind, status, scheduled_message_id FROM auto_reply_events WHERE owner_user_id = 1 AND message_id = (SELECT id FROM messages WHERE ns_message_id = :id)');
    $eventQuery->execute([':id' => 'phase5-stop-message']);
    $automationEvent = $eventQuery->fetch(PDO::FETCH_ASSOC);
    $suite->same('stop', $automationEvent['event_kind'] ?? null);
    $suite->same('queued', $automationEvent['status'] ?? null);
    $scheduledId = (int) ($automationEvent['scheduled_message_id'] ?? 0);
    $suite->true($scheduledId > 0);
    $reply = $database->prepare('SELECT compliance_kind, source_message_id, body, status FROM scheduled_messages WHERE id = :id');
    $reply->execute([':id' => $scheduledId]);
    $replyRow = $reply->fetch(PDO::FETCH_ASSOC);
    $suite->same('stop', $replyRow['compliance_kind'] ?? null);
    $suite->same('queued', $replyRow['status'] ?? null);
    $suite->true(str_contains((string) ($replyRow['body'] ?? ''), 'unsubscribed'));

    $duplicate = $processor->enqueueBatch($subscription, [$event]);
    $suite->same(1, $duplicate['duplicates']);
    $suite->same(0, $duplicate['accepted']);
    $suite->same(0, $processor->processPending(1, 10)['processed']);
    $suite->same(1, (int) $database->query('SELECT COUNT(*) FROM auto_reply_events WHERE owner_user_id = 1')->fetchColumn());
    $suite->same(1, (int) $database->query('SELECT COUNT(*) FROM scheduled_messages WHERE source_message_id IS NOT NULL')->fetchColumn());

    // A changed status webhook is not an exact payload duplicate, but the message-level key
    // must still prevent a second compliance action or scheduled response.
    $statusUpdate = $event;
    $statusUpdate['status'] = 'delivered';
    $statusUpdate['timestamp'] = $base->modify('+3 seconds')->format('Y-m-d\TH:i:s\Z');
    $statusBatch = $processor->enqueueBatch($subscription, [$statusUpdate]);
    $suite->same(1, $statusBatch['accepted']);
    $suite->same(1, $processor->processPending(1, 10)['processed']);
    $suite->same(1, (int) $database->query('SELECT COUNT(*) FROM auto_reply_events WHERE owner_user_id = 1')->fetchColumn());
    $suite->same(1, (int) $database->query('SELECT COUNT(*) FROM scheduled_messages WHERE source_message_id IS NOT NULL')->fetchColumn());

    $provider = new FakeMessagingProvider();
    $worker = new OutboundWorker($database, $provider, new MediaStorage($database));
    $sent = $worker->run(10, $base->modify('+10 seconds'));
    $suite->same(1, $sent['sent']);
    $suite->same(1, count($provider->calls));
    $suite->true(str_contains((string) ($provider->calls[0]['payload']['message'] ?? ''), 'unsubscribed'));
    $suite->same('sent', $database->query('SELECT status FROM auto_reply_events WHERE id = ' . (int) $automationEvent['id'])->fetchColumn());

    $startTime = $base->modify('+12 seconds')->format('Y-m-d\\TH:i:s\\Z');
    $startMessage = insertPhase5InboundMessage($database, 1, 'phase5-start-message', 'START', '15551234567', '15557654321', 'example.invalid', $startTime);
    $startResult = $automation->processMessage(1, $startMessage, $startTime);
    $suite->same('start', $startResult['kind']);
    $suite->same('queued', $startResult['status']);
    $suite->same(true, $outbound->consentState(1, '15557654321', '15551234567')['opted_in']);
    $suite->same($startResult['scheduled_message_id'], $automation->processMessage(1, $startMessage, $startTime)['scheduled_message_id']);

    $helpTime = $base->modify('+14 seconds')->format('Y-m-d\\TH:i:s\\Z');
    $helpMessage = insertPhase5InboundMessage($database, 1, 'phase5-help-message', 'HELP', '15551234567', '15557654321', 'example.invalid', $helpTime);
    $helpResult = $automation->processMessage(1, $helpMessage, $helpTime);
    $suite->same('help', $helpResult['kind']);
    $suite->same('queued', $helpResult['status']);
    $helpBody = $database->query('SELECT body FROM scheduled_messages WHERE id = ' . (int) $helpResult['scheduled_message_id'])->fetchColumn();
    $suite->true(str_contains((string) $helpBody, 'For assistance'));

    $customHelpRule = insertPhase5Rule(
        $database, 1, '15557654321', 'Custom help', 500, 'date_range', 'UTC',
        'Call our support desk during business hours.', ['HELP'], 0, $base->format('Y-m-d'), $base->format('Y-m-d')
    );
    $customHelpTime = $base->modify('+16 seconds')->format('Y-m-d\TH:i:s\Z');
    $customHelpMessage = insertPhase5InboundMessage($database, 1, 'phase5-custom-help-message', 'HELP with account question', '15551234567', '15557654321', 'example.invalid', $customHelpTime);
    $customHelp = $automation->processMessage(1, $customHelpMessage, $customHelpTime);
    $suite->same('help', $customHelp['kind']);
    $suite->same('queued', $customHelp['status']);
    $customHelpQuery = $database->prepare('SELECT auto_reply_rule_id, body FROM scheduled_messages WHERE id = :id');
    $customHelpQuery->execute([':id' => (int) $customHelp['scheduled_message_id']]);
    $customHelpRow = $customHelpQuery->fetch(PDO::FETCH_ASSOC);
    $suite->same($customHelpRule, (int) ($customHelpRow['auto_reply_rule_id'] ?? 0));
    $suite->same('Call our support desk during business hours.', $customHelpRow['body'] ?? null);

    $later = $worker->run(10, $base->modify('+20 seconds'));
    $suite->same(3, $later['sent']);
    $suite->same(4, count($provider->calls));
});

$suite->run('Phase 5 webhook automation changes roll back atomically if reply queueing fails', function () use ($suite): void {
    $database = phase4Database();
    $crypto = new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    $subscription = insertPhase2Subscription($database, $crypto, 1, 'message', 'phase5-rollback-sub', 'phase5-rollback-secret');
    $database->exec("CREATE TRIGGER reject_phase5_reply BEFORE INSERT ON scheduled_messages
        WHEN NEW.source_message_id IS NOT NULL BEGIN SELECT RAISE(ABORT, 'test queue failure'); END");
    $event = [
        'id' => 'phase5-rollback-message',
        'messagesession-id' => 'phase5-rollback-session',
        'domain' => 'example.invalid',
        'user' => 'alice',
        'direction' => 'inbound',
        'type' => 'sms',
        'text' => 'STOP',
        'from-number' => '15551234567',
        'terminating-number' => '15557654321',
        'timestamp' => '2026-12-15T00:00:00Z',
    ];
    $processor = new WebhookEventProcessor($database, $crypto);
    $suite->same(1, $processor->enqueueBatch($subscription, [$event])['accepted']);
    $result = $processor->processPending(1, 10);
    $suite->same(1, $result['failed']);
    $suite->same(0, (int) $database->query("SELECT COUNT(*) FROM messages WHERE ns_message_id = 'phase5-rollback-message'")->fetchColumn());
    $suite->same(0, (int) $database->query("SELECT COUNT(*) FROM sessions_cache WHERE session_id = 'phase5-rollback-session'")->fetchColumn());
    $suite->same(0, (int) $database->query('SELECT COUNT(*) FROM auto_reply_events')->fetchColumn());
    $suite->same(0, (int) $database->query("SELECT COUNT(*) FROM consent_log WHERE remote_number = '15551234567'")->fetchColumn());
    $webhook = $database->query("SELECT status, last_error_code FROM webhook_events WHERE dedupe_key IS NOT NULL LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $suite->same('failed', $webhook['status'] ?? null);
    $suite->same('processing_error', $webhook['last_error_code'] ?? null);
});

$suite->run('Phase 5 priority, inclusive date ranges, timezone conversion, overnight boundaries, and cooldown', function () use ($suite): void {
    $database = phase4Database();
    $outbound = new OutboundService($database, new MediaStorage($database));
    $outbound->recordConsent(1, '15557654321', '15551234567', 'opted_in', 'web form', 'Permission for automatic service replies.', '192.0.2.20');
    $lowRule = insertPhase5Rule(
        $database, 1, '15557654321', 'One-day fallback', 10, 'date_range', 'Asia/Manila',
        'Date range response', ['price'], 0, '2026-12-15', '2026-12-15'
    );
    $highRule = insertPhase5Rule(
        $database, 1, '15557654321', 'Overnight priority', 100, 'weekly', 'Asia/Manila',
        'Overnight response', ['price'], 24, null, null,
        [1 => ['start' => '22:00', 'end' => '02:00']]
    );
    $automation = new InboundAutomationService($database);

    $firstAt = '2026-12-14T14:00:00Z'; // Monday 22:00 in Manila: weekly start is inclusive.
    $firstMessage = insertPhase5InboundMessage($database, 1, 'phase5-window-inside', 'PRICE please', '15551234567', '15557654321', 'example.invalid', $firstAt);
    $first = $automation->processMessage(1, $firstMessage, $firstAt);
    $suite->same('queued', $first['status']);
    $suite->same($highRule, (int) $database->query('SELECT auto_reply_rule_id FROM scheduled_messages WHERE id = ' . (int) $first['scheduled_message_id'])->fetchColumn());
    $suite->same($first['scheduled_message_id'], $automation->processMessage(1, $firstMessage, $firstAt)['scheduled_message_id']);
    $suite->same(1, (int) $database->query('SELECT COUNT(*) FROM scheduled_messages WHERE source_message_id = ' . $firstMessage)->fetchColumn());

    $dateStartAt = '2026-12-15T04:00:00Z'; // Tuesday 12:00 in Manila: inclusive date start, outside the weekly window.
    $dateStartMessage = insertPhase5InboundMessage($database, 1, 'phase5-date-start-inclusive', 'price', '15551234567', '15557654321', 'example.invalid', $dateStartAt);
    $dateStart = $automation->processMessage(1, $dateStartMessage, $dateStartAt);
    $suite->same('queued', $dateStart['status']);
    $suite->same($lowRule, (int) $database->query('SELECT auto_reply_rule_id FROM scheduled_messages WHERE id = ' . (int) $dateStart['scheduled_message_id'])->fetchColumn());

    $cooldownAt = '2026-12-14T16:31:00Z'; // Tuesday 00:31 in Manila: within Monday's overnight window and cooldown.
    $cooldownMessage = insertPhase5InboundMessage($database, 1, 'phase5-cooldown', 'price again', '15551234567', '15557654321', 'example.invalid', $cooldownAt);
    $cooldown = $automation->processMessage(1, $cooldownMessage, $cooldownAt);
    $suite->same('suppressed', $cooldown['status']);
    $suite->same('auto_reply', $cooldown['kind']);
    $suite->same(null, $cooldown['scheduled_message_id']);
    $suite->same('cooldown', $database->query('SELECT detail_code FROM auto_reply_events WHERE message_id = ' . $cooldownMessage)->fetchColumn());

    $endAt = '2026-12-14T18:00:00Z'; // Tuesday 02:00 local: exclusive overnight end, so the lower date rule wins.
    $endMessage = insertPhase5InboundMessage($database, 1, 'phase5-window-end', 'price', '15551234567', '15557654321', 'example.invalid', $endAt);
    $end = $automation->processMessage(1, $endMessage, $endAt);
    $suite->same('queued', $end['status']);
    $suite->same($lowRule, (int) $database->query('SELECT auto_reply_rule_id FROM scheduled_messages WHERE id = ' . (int) $end['scheduled_message_id'])->fetchColumn());

    $afterDateAt = '2026-12-15T18:00:00Z'; // Wednesday 02:00 local: outside both Monday overnight and the inclusive date range.
    $afterDateMessage = insertPhase5InboundMessage($database, 1, 'phase5-date-outside', 'price', '15551234567', '15557654321', 'example.invalid', $afterDateAt);
    $afterDate = $automation->processMessage(1, $afterDateMessage, $afterDateAt);
    $suite->same('no_match', $afterDate['status']);
    $suite->same('no_match', $afterDate['kind']);
    $suite->same(null, $afterDate['scheduled_message_id']);

    $afterCooldownAt = '2026-12-21T14:00:00Z'; // The following Monday 22:00 in Manila, after the 24-hour cooldown.
    $afterCooldownMessage = insertPhase5InboundMessage($database, 1, 'phase5-after-cooldown', 'price', '15551234567', '15557654321', 'example.invalid', $afterCooldownAt);
    $afterCooldown = $automation->processMessage(1, $afterCooldownMessage, $afterCooldownAt);
    $suite->same('queued', $afterCooldown['status']);
    $suite->same($highRule, (int) $database->query('SELECT auto_reply_rule_id FROM scheduled_messages WHERE id = ' . (int) $afterCooldown['scheduled_message_id'])->fetchColumn());
});

$suite->run('Phase 5 automatic reply rules are owner-scoped, sender-scoped, and editable with strict schedule validation', function () use ($suite): void {
    $database = phase4Database();
    $outbound = new OutboundService($database, new MediaStorage($database));
    $rules = new AutoReplyRulesService($database, $outbound);
    $input = [
        'id' => '',
        'name' => 'Price request',
        'sms_number' => '15557654321',
        'priority' => 25,
        'enabled' => true,
        'schedule_type' => 'weekly',
        'starts_at' => '',
        'ends_at' => '',
        'timezone' => 'Asia/Manila',
        'keywords' => "price\npricing",
        'message_text' => 'Our prices vary by service.',
        'cooldown_hours' => 6,
        'windows' => [2 => ['enabled' => true, 'start' => '20:00', 'end' => '02:00']],
    ];
    $id = $rules->save(1, $input);
    $saved = $rules->find(1, $id);
    $suite->same('Price request', $saved['name'] ?? null);
    $suite->same(['price', 'pricing'], $saved['triggers'] ?? null);
    $suite->same('20:00', $saved['windows'][2][0]['start_time'] ?? null);
    $suite->same('02:00', $saved['windows'][2][0]['end_time'] ?? null);
    $suite->same(0, count($rules->rules(2)));
    $suite->same(null, $rules->find(2, $id));

    $input['id'] = (string) $id;
    $input['enabled'] = false;
    $rules->save(1, $input);
    $suite->same(false, $rules->find(1, $id)['enabled'] ?? null);
    $invalid = $input;
    $invalid['id'] = '';
    $invalid['timezone'] = 'EST';
    $suite->throws(static fn () => $rules->save(1, $invalid));
    $suite->throws(static fn () => $rules->delete(2, $id));
    $suite->same(1, count($rules->rules(1)));
    $rules->delete(1, $id);
    $suite->same(0, count($rules->rules(1)));
});

$suite->run('Phase 5 matching rules never cross owners or sender numbers', function () use ($suite): void {
    $database = phase4Database();
    $ownerTwo = insertPhase5Owner($database, 'phase5-bob', 'phase5-bob@example.invalid', 'bob', 'other.invalid', '15550001111');
    insertPhase5AdditionalSender($database, 1, '15557654322');
    $outbound = new OutboundService($database, new MediaStorage($database));
    $outbound->recordConsent(1, '15557654321', '15551234567', 'opted_in', 'web form', 'Permission for owner one.', '192.0.2.20');
    $outbound->recordConsent($ownerTwo, '15550001111', '15551234567', 'opted_in', 'web form', 'Permission for owner two.', '192.0.2.21');
    $today = gmdate('Y-m-d');
    $oneRule = insertPhase5Rule($database, 1, '15557654321', 'Owner one', 50, 'date_range', 'UTC', 'One response', ['price'], 0, $today, $today);
    $twoRule = insertPhase5Rule($database, $ownerTwo, '15550001111', 'Owner two', 50, 'date_range', 'UTC', 'Two response', ['price'], 0, $today, $today);
    $automation = new InboundAutomationService($database);
    $now = gmdate('Y-m-d\\TH:i:s\\Z');

    $messageOne = insertPhase5InboundMessage($database, 1, 'phase5-owner-one-message', 'price please', '15551234567', '15557654321', 'example.invalid', $now);
    $resultOne = $automation->processMessage(1, $messageOne, $now);
    $suite->same($oneRule, (int) $database->query('SELECT auto_reply_rule_id FROM scheduled_messages WHERE id = ' . (int) $resultOne['scheduled_message_id'])->fetchColumn());
    $suite->throws(static fn () => $automation->processMessage($ownerTwo, $messageOne, $now));
    $suite->same(0, (int) $database->query('SELECT COUNT(*) FROM auto_reply_events WHERE owner_user_id = ' . $ownerTwo)->fetchColumn());

    $messageTwo = insertPhase5InboundMessage($database, $ownerTwo, 'phase5-owner-two-message', 'price please', '15551234567', '15550001111', 'other.invalid', $now);
    $resultTwo = $automation->processMessage($ownerTwo, $messageTwo, $now);
    $suite->same($twoRule, (int) $database->query('SELECT auto_reply_rule_id FROM scheduled_messages WHERE id = ' . (int) $resultTwo['scheduled_message_id'])->fetchColumn());
    $suite->true($twoRule !== $oneRule);

    $wrongSenderMessage = insertPhase5InboundMessage($database, 1, 'phase5-other-sender-message', 'price please', '15551234567', '15557654322', 'example.invalid', $now);
    $wrongSender = $automation->processMessage(1, $wrongSenderMessage, $now);
    $suite->same('no_match', $wrongSender['status']);
    $suite->same(0, (int) $database->query('SELECT COUNT(*) FROM scheduled_messages WHERE source_message_id = ' . $wrongSenderMessage)->fetchColumn());
});

$suite->run('Phase 5 queued auto-replies are rechecked for opt-out immediately before worker delivery', function () use ($suite): void {
    $database = phase4Database();
    $media = new MediaStorage($database);
    $outbound = new OutboundService($database, $media);
    $outbound->recordConsent(1, '15557654321', '15551234567', 'opted_in', 'web form', 'Permission for service reminders.', '192.0.2.20');
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $nowSql = $now->format('Y-m-d\\TH:i:s\\Z');
    $today = $now->format('Y-m-d');
    insertPhase5Rule($database, 1, '15557654321', 'Appointment details', 50, 'date_range', 'UTC', 'Please contact the office for an appointment.', ['appointment'], 0, $today, $today);
    $automation = new InboundAutomationService($database);
    $message = insertPhase5InboundMessage($database, 1, 'phase5-optout-before-send', 'appointment details', '15551234567', '15557654321', 'example.invalid', $nowSql);
    $queued = $automation->processMessage(1, $message, $nowSql);
    $suite->same('queued', $queued['status']);

    $outbound->recordConsent(1, '15557654321', '15551234567', 'opted_out', 'STOP received after queue', 'Recipient requested no more service messages.', '192.0.2.20');
    $provider = new FakeMessagingProvider();
    $worker = new OutboundWorker($database, $provider, $media);
    $result = $worker->run(10, $now->modify('+10 seconds'));
    $suite->same(1, $result['failed']);
    $suite->same(0, count($provider->calls));
    $scheduled = $database->prepare('SELECT status, last_error_code FROM scheduled_messages WHERE id = :id');
    $scheduled->execute([':id' => (int) $queued['scheduled_message_id']]);
    $row = $scheduled->fetch(PDO::FETCH_ASSOC);
    $suite->same('failed', $row['status'] ?? null);
    $suite->same('recipient_opted_out', $row['last_error_code'] ?? null);
    $suite->same('failed', $database->query('SELECT status FROM auto_reply_events WHERE message_id = ' . $message)->fetchColumn());

    $later = $now->modify('+1 second')->format('Y-m-d\\TH:i:s\\Z');
    $blockedMessage = insertPhase5InboundMessage($database, 1, 'phase5-optout-suppresses-new-rule', 'appointment', '15551234567', '15557654321', 'example.invalid', $later);
    $blocked = $automation->processMessage(1, $blockedMessage, $later);
    $suite->same('suppressed', $blocked['status']);
    $suite->same('recipient_opted_out', $database->query('SELECT detail_code FROM auto_reply_events WHERE message_id = ' . $blockedMessage)->fetchColumn());
    $suite->same(0, (int) $database->query('SELECT COUNT(*) FROM scheduled_messages WHERE source_message_id = ' . $blockedMessage)->fetchColumn());
});

$suite->finish();
