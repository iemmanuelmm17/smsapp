<?php
declare(strict_types=1);

use SmsApp\Administration\SenderNumberCsv;
use SmsApp\Administration\SharedAccessProvisioning;
use SmsApp\Administration\SharedAccessWithdrawal;
use SmsApp\Administration\SharedNumberRevocation;
use SmsApp\Administration\SharedNumberGrant;
use SmsApp\Administration\SharedIdentityMembershipGrant;
use SmsApp\Administration\SharedIdentityMembershipRevocation;
use SmsApp\Administration\SharedMembershipReadiness;
use SmsApp\Config\SettingsRepository;
use SmsApp\Config\SettingsValidator;
use SmsApp\Database\Connection;
use SmsApp\Database\Migrator;
use SmsApp\Database\Seeder;
use SmsApp\Database\SqliteRateLimiter;
use SmsApp\Database\SqliteTokenCache;
use SmsApp\Http\Request;
use SmsApp\Http\Response;
use SmsApp\Http\Router;
use SmsApp\Http\View;
use SmsApp\Http\SecurityHeaders;
use SmsApp\Http\Controllers\ContactsController;
use SmsApp\Http\Controllers\InboxController;
use SmsApp\Http\Controllers\OperationsController;
use SmsApp\Http\Controllers\OutboundController;
use SmsApp\Http\Controllers\UserAdminController;
use SmsApp\Http\Controllers\WebhookController;
use SmsApp\Messaging\AutoReplyRulesService;
use SmsApp\Messaging\ContactsService;
use SmsApp\Messaging\CanonicalHistoryResolver;
use SmsApp\Messaging\CanonicalHistoryInventory;
use SmsApp\Messaging\CanonicalHistoryPlan;
use SmsApp\Messaging\SharedHistoryBackfill;
use SmsApp\Messaging\SharedHistoryComparison;
use SmsApp\Messaging\SharedArchiveReader;
use SmsApp\Messaging\SharedArchiveUnreadCounts;
use SmsApp\Messaging\SharedArchiveBulkActions;
use SmsApp\Messaging\SharedArchiveReadiness;
use SmsApp\Messaging\SharedArchiveDirectory;
use SmsApp\Messaging\SharedArchiveExport;
use SmsApp\Messaging\SharedArchiveNotificationEligibility;
use SmsApp\Messaging\SharedArchiveNotificationPreview;
use SmsApp\Messaging\SharedArchiveNotificationQueuePrototype;
use SmsApp\Messaging\SharedArchiveReplySender;
use SmsApp\Messaging\SharedSyncGuard;
use SmsApp\Messaging\SharedSyncWriter;
use SmsApp\Messaging\SharedSyncReadiness;
use SmsApp\Messaging\SharedMediaReadiness;
use SmsApp\Messaging\SharedMediaStager;
use SmsApp\Messaging\SharedMediaArchive;
use SmsApp\Messaging\CanonicalHistoryCandidateBackfill;
use SmsApp\Messaging\ConversationExportService;
use SmsApp\Messaging\InboxService;
use SmsApp\Messaging\NotificationService;
use SmsApp\Messaging\NotificationWorker;
use SmsApp\Messaging\OutboundMediaLinker;
use SmsApp\Messaging\InboundAutomationService;
use SmsApp\Messaging\MessageSyncService;
use SmsApp\Messaging\MediaStorage;
use SmsApp\Messaging\OutboundService;
use SmsApp\Messaging\OutboundWorker;
use SmsApp\Messaging\PhoneNumber;
use SmsApp\Messaging\SenderAccess;
use SmsApp\Messaging\QuietHours;
use SmsApp\Messaging\SubscriptionManager;
use SmsApp\Messaging\WebhookEventProcessor;
use SmsApp\NetSapiens\DTO\HttpResponse;
use SmsApp\NetSapiens\DTO\TokenData;
use SmsApp\NetSapiens\NetSapiensClient;
use SmsApp\NetSapiens\NetSapiensException;
use SmsApp\Operations\EncryptedBackupService;
use SmsApp\Operations\MaintenanceService;
use SmsApp\Reporting\OperationsReportService;
use SmsApp\Security\Auth;
use SmsApp\Security\Csrf;
use SmsApp\Security\LoginThrottle;
use SmsApp\Security\PasswordHasher;
use SmsApp\Support\Crypto;
use SmsApp\Support\Flash;
use SmsApp\Support\HttpException;
use SmsApp\Support\Logger;
use SmsApp\Support\Paths;
use SmsApp\Tests\Fakes\CanonicalHistoryPrototype;
use SmsApp\Tests\Fakes\FakeHttpTransport;
use SmsApp\Tests\Fakes\FakeMessagingProvider;
use SmsApp\Tests\Fakes\FakeSmtpTransport;
use SmsApp\Tests\Fakes\MemoryTokenCache;
use SmsApp\Tests\Fakes\NoopRateLimiter;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require __DIR__ . DIRECTORY_SEPARATOR . 'Fakes' . DIRECTORY_SEPARATOR . 'CanonicalHistoryPrototype.php';
require __DIR__ . DIRECTORY_SEPARATOR . 'Fakes' . DIRECTORY_SEPARATOR . 'FakeHttpTransport.php';
require __DIR__ . DIRECTORY_SEPARATOR . 'Fakes' . DIRECTORY_SEPARATOR . 'MemoryTokenCache.php';
require __DIR__ . DIRECTORY_SEPARATOR . 'Fakes' . DIRECTORY_SEPARATOR . 'NoopRateLimiter.php';
require __DIR__ . DIRECTORY_SEPARATOR . 'Fakes' . DIRECTORY_SEPARATOR . 'FakeMessagingProvider.php';
require __DIR__ . DIRECTORY_SEPARATOR . 'Fakes' . DIRECTORY_SEPARATOR . 'FakeSmtpTransport.php';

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

/** Remove one legacy constraint only in in-memory shared-inbox fixtures. */
function sharedIdentityFixtureCoreSql(string $sql): string
{
    $sql = str_replace("\r\n", "\n", $sql);
    $result = str_replace("    updated_at TEXT NOT NULL,\n    UNIQUE (ns_user, ns_domain)\n", "    updated_at TEXT NOT NULL\n", $sql, $count);
    if ($count !== 1) {
        throw new RuntimeException('The test fixture could not locate the legacy identity constraint.');
    }
    return $result;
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

function phase6Database(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    (new Migrator())->migrate($pdo, dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations');
    return $pdo;
}

function insertPhase6User(PDO $pdo, string $username, string $domain = '', ?string $nsUser = null, string $status = 'active'): int
{
    $now = '2026-12-15T00:00:00Z';
    $user = $pdo->prepare('INSERT INTO users (username, email, password_hash, role, status, timezone, created_at, updated_at)
        VALUES (:username, :email, \'hash\', \'user\', :status, \'UTC\', :created, :updated)');
    $user->execute([
        ':username' => $username,
        ':email' => $username . '@example.invalid',
        ':status' => $status,
        ':created' => $now,
        ':updated' => $now,
    ]);
    $userId = (int) $pdo->lastInsertId();
    if ($domain !== '') {
        $link = $pdo->prepare('INSERT INTO user_ns_links (user_id, ns_user, ns_domain, timezone, created_at, updated_at)
            VALUES (:user_id, :ns_user, :domain, \'UTC\', :created, :updated)');
        $link->execute([
            ':user_id' => $userId,
            ':ns_user' => $nsUser ?? $username,
            ':domain' => $domain,
            ':created' => $now,
            ':updated' => $now,
        ]);
    }
    return $userId;
}

/** @return array<string, string> */
function phase6ContactInput(array $overrides = []): array
{
    return array_replace([
        'first_name' => 'Jordan',
        'middle_name' => '',
        'last_name' => 'Example',
        'email' => 'jordan@example.invalid',
        'company' => 'Example Co',
        'work_phone' => '15551234567',
        'cell_phone' => '',
        'fax_phone' => '',
        'home_phone' => '',
        'notes' => '',
        'tags' => '',
    ], $overrides);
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
            echo "FAIL  {$name}: " . get_class($exception) . " at " . $exception->getFile() . ':' . $exception->getLine() . ' ' . $exception->getMessage() . "\n";
        }
    }

    public function same(mixed $expected, mixed $actual): void
    {
        if ($expected !== $actual) {
            $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0] ?? [];
            throw new RuntimeException(sprintf('Values differ at assertion line %d (expected %s, got %s).',
                (int) ($caller['line'] ?? 0), get_debug_type($expected), get_debug_type($actual)));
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

$suite->run('all SQLite migrations apply and FTS5 indexes messages and contacts', function () use ($pdo, $suite): void {
    (new Migrator())->migrate($pdo, dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations');
    $count = (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table'")->fetchColumn();
    $suite->true($count >= 42);
    $suite->same(23, (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn());
    $webhookColumns = array_column($pdo->query('PRAGMA table_info(webhook_events)')->fetchAll(), 'name');
    $suite->true(in_array('payload_purged_at', $webhookColumns, true));
    $suite->same(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'idx_webhook_payload_retention'")->fetchColumn());
    $scheduledColumns = array_column($pdo->query('PRAGMA table_info(scheduled_messages)')->fetchAll(), 'name');
    $suite->true(in_array('depends_on_id', $scheduledColumns, true));
    $dependencyForeignKey = $pdo->query('PRAGMA foreign_key_list(scheduled_messages)')->fetchAll();
    $suite->true((bool) array_filter($dependencyForeignKey, static fn (array $foreignKey): bool => ($foreignKey['from'] ?? '') === 'depends_on_id'
        && ($foreignKey['table'] ?? '') === 'scheduled_messages' && strtoupper((string) ($foreignKey['on_delete'] ?? '')) === 'CASCADE'));
    $suite->same(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'idx_scheduled_message_dependency'")->fetchColumn());
    $pdo->exec("INSERT INTO users (username, email, password_hash, role, status, timezone, created_at, updated_at) VALUES ('test', 'test@example.invalid', 'hash', 'user', 'active', 'UTC', 'now', 'now')");
    $suite->throws(static fn () => $pdo->exec("INSERT INTO contacts_cache (owner_user_id, ns_contact_id, scope, ns_domain, created_at, updated_at) VALUES (1, 'unlinked-personal', 'personal', 'example.invalid', 'now', 'now')"));
    $suite->throws(static fn () => $pdo->exec("INSERT INTO contacts_cache (owner_user_id, ns_contact_id, scope, ns_domain, created_at, updated_at) VALUES (NULL, 'orphan-shared', 'shared', 'orphan.invalid', 'now', 'now')"));
    $link = $pdo->prepare("INSERT INTO user_ns_links (user_id, ns_user, ns_domain, timezone, created_at, updated_at) VALUES (1, 'test', 'example.invalid', 'UTC', 'now', 'now')");
    $link->execute();
    $suite->throws(static fn () => $pdo->exec("INSERT INTO contacts_cache (owner_user_id, ns_contact_id, scope, ns_domain, created_at, updated_at) VALUES (1, 'wrong-domain', 'personal', 'other.invalid', 'now', 'now')"));
    $pdo->exec("INSERT INTO sessions_cache (owner_user_id, ns_domain, session_id, created_at, updated_at) VALUES (1, 'example.invalid', 'session-1', 'now', 'now')");
    $pdo->exec("INSERT INTO messages (owner_user_id, session_id, ns_message_id, direction, text, occurred_at, created_at, updated_at) VALUES (1, 'session-1', 'message-1', 'inbound', 'migration test phrase', 'now', 'now', 'now')");
    $matches = (int) $pdo->query("SELECT COUNT(*) FROM message_search WHERE message_search MATCH 'phrase'")->fetchColumn();
    $suite->same(1, $matches);
    $attempt = $pdo->prepare(
        "INSERT INTO message_media_import_attempts (owner_user_id, message_id, attempted_at, result)
         VALUES (1, 1, '2026-12-15T00:00:00Z', 'pending')"
    );
    $attempt->execute();
    $suite->throws(static fn () => $pdo->exec(
        "INSERT INTO message_media_import_attempts (owner_user_id, message_id, attempted_at, result)
         VALUES (999, 1, '2026-12-15T00:00:00Z', 'pending')"
    ));
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('later migrations upgrade a database that already applied Phase 1', function () use ($suite): void {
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
    $suite->same(23, count($versions));
    $suite->true(in_array('010_phase8_operations.sql', $versions, true));
    $suite->true(in_array('011_message_media_links.sql', $versions, true));
    $suite->true(in_array('012_outbound_message_dependencies.sql', $versions, true));
    $suite->true(in_array('013_private_provider_media_import.sql', $versions, true));
    $suite->true(in_array('014_shared_identity_foundation.sql', $versions, true));
    $suite->true(in_array('015_queued_sender_attribution.sql', $versions, true));
    $suite->true(in_array('016_many_identity_membership_foundation.sql', $versions, true));
    $suite->true(in_array('017_canonical_history_candidates.sql', $versions, true));
    $suite->true(in_array('018_shared_history_storage.sql', $versions, true));
    $suite->true(in_array('019_shared_notification_archive.sql', $versions, true));
    $suite->true(in_array('020_shared_history_ownership_guards.sql', $versions, true));
    $suite->true(in_array('021_shared_media_archive.sql', $versions, true));
    $suite->true(in_array('022_shared_dependency_archives.sql', $versions, true));
    $suite->true(in_array('023_shared_scheduled_archive.sql', $versions, true));
    $subscriptionColumns = array_column($upgradePdo->query('PRAGMA table_info(ns_subscriptions)')->fetchAll(), 'name');
    $webhookColumns = array_column($upgradePdo->query('PRAGMA table_info(webhook_events)')->fetchAll(), 'name');
    $suite->true(in_array('payload_purged_at', $webhookColumns, true));
    $suite->true(in_array('callback_secret_hash', $subscriptionColumns, true));
    $suite->true(in_array('callback_url_ciphertext', $subscriptionColumns, true));
    $sessionColumns = array_column($upgradePdo->query('PRAGMA table_info(sessions_cache)')->fetchAll(), 'name');
    $suite->true(in_array('local_read_status', $sessionColumns, true));
    $scheduledColumns = array_column($upgradePdo->query('PRAGMA table_info(scheduled_messages)')->fetchAll(), 'name');
    $suite->true(in_array('depends_on_id', $scheduledColumns, true));
    $suite->true(in_array('idempotency_key', $scheduledColumns, true));
    $suite->true(in_array('recipients_json', $scheduledColumns, true));
    $suite->true(in_array('message_type', $scheduledColumns, true));
    $suite->same(1, (int) $upgradePdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'messaging_preferences'")->fetchColumn());
});

$suite->run('shared identity foundation upgrades and mirrors links without enabling sharing', function () use ($suite): void {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('CREATE TABLE schema_migrations (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
    $directory = dirname(__DIR__) . '/database/migrations';
    foreach (array_slice(glob($directory . '/*.sql') ?: [], 0, 13) as $file) {
        $pdo->exec((string) file_get_contents($file));
        $mark = $pdo->prepare("INSERT INTO schema_migrations (version, applied_at) VALUES (:version, 'now')");
        $mark->execute([':version' => basename($file)]);
    }
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('one','one@example.invalid','hash','user','active','now','now'), ('two','two@example.invalid','hash','user','active','now','now');
        INSERT INTO user_ns_links (user_id,ns_user,ns_domain,timezone,created_at,updated_at) VALUES (1,'alice','example.invalid','UTC','old','old');
        INSERT INTO sessions_cache (owner_user_id,ns_domain,session_id,created_at,updated_at) VALUES (1,'example.invalid','existing-session','now','now')");
    (new Migrator())->migrate($pdo, $directory);
    $suite->same(23, (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn());
    $suite->same('existing-session', $pdo->query('SELECT session_id FROM sessions_cache')->fetchColumn());
    $suite->same('alice', $pdo->query('SELECT i.ns_user FROM provider_identities i JOIN provider_identity_memberships m ON m.identity_id = i.id WHERE m.user_id = 1')->fetchColumn());
    $originalId = (int) $pdo->query('SELECT identity_id FROM provider_identity_memberships WHERE user_id = 1')->fetchColumn();
    $suite->throws(static fn () => $pdo->exec("INSERT INTO user_ns_links (user_id,ns_user,ns_domain,timezone,created_at,updated_at) VALUES (2,'alice','example.invalid','UTC','now','now')"));
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM provider_identity_memberships')->fetchColumn());
    $pdo->exec("INSERT INTO user_ns_links (user_id,ns_user,ns_domain,timezone,created_at,updated_at) VALUES (2,'bob','example.invalid','UTC','now','now')");
    $suite->same('bob', $pdo->query('SELECT i.ns_user FROM provider_identities i JOIN provider_identity_memberships m ON m.identity_id = i.id WHERE m.user_id = 2')->fetchColumn());
    $pdo->exec("UPDATE user_ns_links SET ns_user = 'carol', updated_at = 'new' WHERE user_id = 2");
    $suite->same('carol', $pdo->query('SELECT i.ns_user FROM provider_identities i JOIN provider_identity_memberships m ON m.identity_id = i.id WHERE m.user_id = 2')->fetchColumn());
    $pdo->exec('DELETE FROM user_ns_links WHERE user_id = 1');
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM provider_identity_memberships WHERE user_id = 1')->fetchColumn());
    $pdo->exec("INSERT INTO user_ns_links (user_id,ns_user,ns_domain,timezone,created_at,updated_at) VALUES (1,'alice','example.invalid','UTC','new','new')");
    $suite->same($originalId, (int) $pdo->query('SELECT identity_id FROM provider_identity_memberships WHERE user_id = 1')->fetchColumn());
    (new Migrator())->migrate($pdo, $directory);
    $suite->same(23, (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('many identity membership migration preserves legacy links and isolates mirror triggers', function () use ($suite): void {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('CREATE TABLE schema_migrations (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
    $directory = dirname(__DIR__) . '/database/migrations';
    $files = glob($directory . '/*.sql') ?: [];
    sort($files, SORT_STRING);
    foreach (array_slice($files, 0, 15) as $file) {
        $pdo->exec((string) file_get_contents($file));
        $pdo->prepare("INSERT INTO schema_migrations (version, applied_at) VALUES (:version, 'now')")->execute([':version' => basename($file)]);
    }
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('first','first@example.invalid','hash','user','active','now','now'),
        ('second','second@example.invalid','hash','user','active','now','now');
        INSERT INTO user_ns_links (user_id,ns_user,ns_domain,timezone,created_at,updated_at) VALUES
        (1,'alice','example.invalid','UTC','original','updated'),(2,'bob','example.invalid','UTC','original','updated');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES
        ('15557654321','example.invalid','alice','support',1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,1,'now');
        INSERT INTO sessions_cache (owner_user_id,ns_domain,session_id,smsani,created_at,updated_at) VALUES (1,'example.invalid','kept-session','15557654321','now','now');
        INSERT INTO messages (owner_user_id,session_id,ns_message_id,direction,text,occurred_at,created_at,updated_at) VALUES (1,'kept-session','kept-message','inbound','preserved','now','now','now')");
    $before = $pdo->query('SELECT user_id,identity_id,created_at,updated_at FROM provider_identity_memberships ORDER BY user_id')->fetchAll();
    (new Migrator())->migrate($pdo, $directory);
    $suite->same($before, $pdo->query('SELECT user_id,identity_id,created_at,updated_at FROM provider_identity_memberships ORDER BY user_id')->fetchAll());
    $suite->same('preserved', $pdo->query("SELECT text FROM messages WHERE ns_message_id='kept-message'")->fetchColumn());
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers')->fetchColumn());
    $suite->same(23, (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn());
    $suite->throws(static fn () => $pdo->exec("INSERT INTO user_ns_links (user_id,ns_user,ns_domain,timezone,created_at,updated_at) VALUES (2,'alice','example.invalid','UTC','now','now')"));
    // Insert additional memberships directly only in this fixture; application access stays disabled.
    $pdo->exec("INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at)
        SELECT 1,id,'extra','extra' FROM provider_identities WHERE ns_user='bob';");
    $pdo->exec("INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at)
        SELECT 2,id,'extra','extra' FROM provider_identities WHERE ns_user='alice';");
    $suite->same(4, (int) $pdo->query('SELECT COUNT(*) FROM provider_identity_memberships')->fetchColumn());
    $suite->throws(static fn () => $pdo->exec("INSERT INTO provider_identity_memberships SELECT user_id,identity_id,created_at,updated_at FROM provider_identity_memberships LIMIT 1"));
    $pdo->exec("UPDATE user_ns_links SET ns_user='carol',updated_at='changed' WHERE user_id=1");
    $suite->same(1, (int) $pdo->query("SELECT COUNT(*) FROM provider_identity_memberships m JOIN provider_identities i ON i.id=m.identity_id WHERE m.user_id=1 AND i.ns_user='bob'")->fetchColumn());
    $suite->same(1, (int) $pdo->query("SELECT COUNT(*) FROM provider_identity_memberships m JOIN provider_identities i ON i.id=m.identity_id WHERE m.user_id=1 AND i.ns_user='carol'")->fetchColumn());
    $suite->same(0, (int) $pdo->query("SELECT COUNT(*) FROM provider_identity_memberships m JOIN provider_identities i ON i.id=m.identity_id WHERE m.user_id=1 AND i.ns_user='alice'")->fetchColumn());
    $pdo->exec('DELETE FROM user_ns_links WHERE user_id=1');
    $suite->same(1, (int) $pdo->query("SELECT COUNT(*) FROM provider_identity_memberships m JOIN provider_identities i ON i.id=m.identity_id WHERE m.user_id=1 AND i.ns_user='bob'")->fetchColumn());
    $suite->same(2, (int) $pdo->query('SELECT COUNT(*) FROM provider_identity_memberships WHERE user_id=2')->fetchColumn());
    (new Migrator())->migrate($pdo, $directory);
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared identity readiness reports mirror drift and stale assignments without modifying data', function () use ($suite): void {
    $pdo = phase4Database();
    $check = new \SmsApp\Administration\SharedIdentityReadiness($pdo);
    $normal = $check->inspect();
    $suite->same(1, $normal['legacy_links']);
    $suite->same(1, $normal['memberships']);
    $suite->same(0, $normal['missing_memberships']);
    $suite->same(0, $normal['extra_memberships']);
    $suite->same(0, $normal['mismatched_memberships']);
    $suite->same(0, $normal['assignments_without_matching_identity']);
    $pdo->exec("UPDATE sms_numbers SET owner_ns_user = 'different' WHERE id = 1");
    $suite->same(1, $check->inspect()['assignments_without_matching_identity']);
    $pdo->exec("UPDATE sms_numbers SET owner_ns_user = 'alice' WHERE id = 1");
    $pdo->exec("INSERT INTO provider_identities (ns_user, ns_domain, created_at) VALUES ('other', 'example.invalid', 'now')");
    $pdo->exec("UPDATE provider_identity_memberships SET identity_id = (SELECT id FROM provider_identities WHERE ns_user = 'other') WHERE user_id = 1");
    $suite->same(1, $check->inspect()['mismatched_memberships']);
    $pdo->exec('DELETE FROM provider_identity_memberships WHERE user_id = 1');
    $suite->same(1, $check->inspect()['missing_memberships']);
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES ('extra','extra@example.invalid','hash','user','active','now','now')");
    $pdo->exec("INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) SELECT 2,id,'now','now' FROM provider_identities WHERE ns_user = 'other'");
    $before = $pdo->query('SELECT COUNT(*) FROM provider_identity_memberships')->fetchColumn();
    $suite->same(1, $check->inspect()['extra_memberships']);
    $suite->same($before, $pdo->query('SELECT COUNT(*) FROM provider_identity_memberships')->fetchColumn());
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
    $suite->same(23, (int) $upgradePdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn());
    $suite->same('existing queued message', $upgradePdo->query('SELECT body FROM scheduled_messages WHERE id = 1')->fetchColumn());
    $oldAttribution = $upgradePdo->query('SELECT initiated_by_user_id, initiated_by_username FROM scheduled_messages WHERE id = 1')->fetch();
    $suite->same(null, $oldAttribution['initiated_by_user_id']);
    $suite->same(null, $oldAttribution['initiated_by_username']);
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
    $suite->same(4, $latestThread['cached_count']);
    $suite->true($latestThread['has_older'] && $latestThread['is_latest']);
    $olderThread = $inbox->thread(1, 'session-alpha', $filters, $latestThread['older_cursor'], 2);
    $suite->same(['thread-message-1', 'thread-message-2'], array_column($olderThread['messages'], 'ns_message_id'));
    $suite->same(false, $olderThread['has_older']);
    $suite->same(false, $olderThread['is_latest']);

    $inbox->setReadStatus(1, 'session-alpha', false);
    $localStateQuery = $inboxPdo->prepare('SELECT last_status, local_read_status, updated_at FROM sessions_cache WHERE owner_user_id = 1 AND session_id = :session_id');
    $localStateQuery->execute([':session_id' => 'session-alpha']);
    $localState = $localStateQuery->fetch();
    $suite->same('unread', $localState['last_status'] ?? null);
    $suite->same('read', $localState['local_read_status'] ?? null);
    $suite->true(preg_match('/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}Z$/D', (string) ($localState['updated_at'] ?? '')) === 1);
    $readFilters = $inbox->normalizeFilters(['status' => 'read'], $folders);
    $suite->true(in_array('session-alpha', array_column($inbox->pageSessions(1, $readFilters)['sessions'], 'session_id'), true));
    $inbox->setReadStatus(1, 'session-alpha', true);
    $unreadFilters = $inbox->normalizeFilters(['status' => 'unread'], $folders);
    $suite->true(in_array('session-alpha', array_column($inbox->pageSessions(1, $unreadFilters)['sessions'], 'session_id'), true));

    $inbox->moveToFolder(1, 'session-alpha', 'deleted');
    $folderTimestamp = $inboxPdo->prepare('SELECT updated_at FROM session_folder WHERE owner_user_id = 1 AND session_id = :session_id');
    $folderTimestamp->execute([':session_id' => 'session-alpha']);
    $suite->true(preg_match('/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}Z$/D', (string) $folderTimestamp->fetchColumn()) === 1);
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

$suite->run('Inbox previews prefer recent cached text and completed outbound records resolve message status', function () use ($suite): void {
    $pdo = phase4Database();
    $now = '2026-12-15T00:00:00Z';
    $pdo->prepare(
        'INSERT INTO sessions_cache (owner_user_id, ns_domain, session_id, remote, smsani, last_timestamp,
            last_mesg, last_sender, last_status, last_mesg_type, created_at, updated_at)
         VALUES (1, \'example.invalid\', \'status-preview-session\', \'15551234567\', \'15557654321\',
            \'2026-12-15T09:00:00Z\', \'stale session preview\', \'old sender\', \'read\', \'sms\', :created, :updated)'
    )->execute([':created' => $now, ':updated' => $now]);
    $insertMessage = $pdo->prepare(
        'INSERT INTO messages (owner_user_id, session_id, ns_message_id, direction, type, status, text,
            from_num, to_num, occurred_at, created_at, updated_at)
         VALUES (1, \'status-preview-session\', :message_id, :direction, :type, :status, :text,
            :from_num, :to_num, :occurred_at, :created, :updated)'
    );
    $insertMessage->execute([
        ':message_id' => 'status-preview-scheduled',
        ':direction' => 'outbound',
        ':type' => 'sms',
        ':status' => 'sending',
        ':text' => 'latest cached outbound preview',
        ':from_num' => '15557654321',
        ':to_num' => '15551234567',
        ':occurred_at' => '2026-12-15T10:00:00Z',
        ':created' => $now,
        ':updated' => $now,
    ]);
    $scheduledMessageId = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO scheduled_messages (owner_user_id, sms_number, recipient_number, body, scheduled_at, timezone,
            status, sent_at, created_at, updated_at, provider_message_id, message_id)
         VALUES (1, \'15557654321\', \'15551234567\', \'queued reply\', :scheduled_at, \'UTC\', \'sent\',
            :sent_at, :created, :updated, \'status-preview-scheduled\', :message_id)'
    )->execute([
        ':scheduled_at' => '2026-12-15T10:00:00Z',
        ':sent_at' => '2026-12-15T10:00:00Z',
        ':created' => $now,
        ':updated' => $now,
        ':message_id' => $scheduledMessageId,
    ]);

    $insertMessage->execute([
        ':message_id' => 'status-preview-campaign',
        ':direction' => 'outbound',
        ':type' => 'mms',
        ':status' => 'unknown',
        ':text' => 'provider-confirmed campaign message',
        ':from_num' => '15557654321',
        ':to_num' => '15551234567',
        ':occurred_at' => '2026-12-15T11:00:00Z',
        ':created' => $now,
        ':updated' => $now,
    ]);
    $campaignMessageId = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO campaigns (owner_user_id, name, sms_number, body, status, scheduled_at, timezone,
            throttle_per_minute, created_at, updated_at)
         VALUES (1, \'status preview campaign\', \'15557654321\', \'campaign\', \'completed\', :scheduled_at,
            \'UTC\', 30, :created, :updated)'
    )->execute([':scheduled_at' => '2026-12-15T11:00:00Z', ':created' => $now, ':updated' => $now]);
    $campaignId = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO campaign_recipients (campaign_id, recipient_number, status, attempts, created_at, updated_at,
            provider_message_id, message_id)
         VALUES (:campaign_id, \'15551234567\', \'delivered\', 1, :created, :updated,
            \'status-preview-campaign\', :message_id)'
    )->execute([
        ':campaign_id' => $campaignId,
        ':created' => $now,
        ':updated' => $now,
        ':message_id' => $campaignMessageId,
    ]);

    $insertMessage->execute([
        ':message_id' => 'status-preview-inbound',
        ':direction' => 'inbound',
        ':type' => 'sms',
        ':status' => 'unknown',
        ':text' => 'new inbound text preview',
        ':from_num' => '15551234567',
        ':to_num' => '15557654321',
        ':occurred_at' => '2026-12-15T12:00:00Z',
        ':created' => $now,
        ':updated' => $now,
    ]);

    $inbox = new InboxService($pdo);
    $filters = ['folder' => 'inbox', 'q' => '', 'status' => 'all', 'type' => 'all'];
    $preview = $inbox->pageSessions(1, $filters)['sessions'][0] ?? [];
    $suite->same('new inbound text preview', $preview['last_mesg'] ?? null);
    $suite->same('sms', $preview['last_mesg_type'] ?? null);
    $thread = $inbox->thread(1, 'status-preview-session', $filters, null, 10);
    $statuses = array_column($thread['messages'], 'inbox_status', 'ns_message_id');
    $suite->same('sent', $statuses['status-preview-scheduled'] ?? null);
    $suite->same('delivered', $statuses['status-preview-campaign'] ?? null);
    $suite->same('received', $statuses['status-preview-inbound'] ?? null);
});

$suite->run('unscheduled one-off SMS sends synchronously while quiet hours, opt-outs, and future dates remain protected', function () use ($suite): void {
    $pdo = phase4Database();
    $provider = new FakeMessagingProvider();
    $provider->sendOutcomes = [['message-id' => 'immediate-sms-provider-id']];
    $savedSession = $_SESSION;
    $_SESSION['user_id'] = 1;
    $_SESSION['auth_version'] = 1;
    $_SESSION['last_activity'] = time();
    try {
        $auth = new Auth($pdo, new Csrf());
        $controller = new OutboundController(
            $pdo,
            $auth,
            new \SmsApp\Http\View(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views'),
            'Test',
            $provider
        );
        $immediate = new Request('POST', '/app/outbound/message', [], [
            'sms_number' => '15557654321',
            'recipients' => '15551234567',
            'body' => 'Send without a queue worker',
            'scheduled_local' => '',
        ], [], '127.0.0.1', 'Immediate outbound test');
        $response = $controller->queueMessage($immediate);
        $suite->same(303, $response->status);
        $suite->same(1, count($provider->calls));
        $suite->same('sms', $provider->calls[0]['payload']['type'] ?? null);
        $suite->same('Send without a queue worker', $provider->calls[0]['payload']['message'] ?? null);
        $sent = $pdo->query("SELECT status, provider_message_id FROM scheduled_messages WHERE body = 'Send without a queue worker' LIMIT 1")->fetch();
        $suite->same('sent', $sent['status'] ?? null);
        $suite->same('immediate-sms-provider-id', $sent['provider_message_id'] ?? null);

        $futureLocal = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))
            ->modify('+10 minutes')
            ->format('Y-m-d\\TH:i');
        $future = new Request('POST', '/app/outbound/message', [], [
            'sms_number' => '15557654321',
            'recipients' => '15551234567',
            'body' => 'Keep this future-dated',
            'scheduled_local' => $futureLocal,
        ], [], '127.0.0.1', 'Future outbound test');
        $controller->queueMessage($future);
        $queued = $pdo->query("SELECT status, scheduled_at FROM scheduled_messages WHERE body = 'Keep this future-dated' LIMIT 1")->fetch();
        $suite->same('queued', $queued['status'] ?? null);
        $suite->true((new DateTimeImmutable((string) $queued['scheduled_at'], new DateTimeZone('UTC'))) > new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $suite->same(1, count($provider->calls));

        $provider->sendOutcomes = [
            new NetSapiensException('rate_limited', 429, true),
            ['message-id' => 'immediate-rate-limit-retry-id'],
        ];
        $rateLimitedRequest = new Request('POST', '/app/outbound/message', [], [
            'sms_number' => '15557654321',
            'recipients' => '15551234567',
            'body' => 'Retry a definite provider rate limit safely',
            'scheduled_local' => '',
        ], [], '127.0.0.1', 'Immediate rate-limit test');
        $controller->queueMessage($rateLimitedRequest);
        $rateLimitedRow = $pdo->query("SELECT id, status, scheduled_at, last_error_code FROM scheduled_messages WHERE body = 'Retry a definite provider rate limit safely' LIMIT 1")->fetch();
        $suite->same('queued', $rateLimitedRow['status'] ?? null);
        $suite->same('rate_limited', $rateLimitedRow['last_error_code'] ?? null);
        $suite->true((new DateTimeImmutable((string) $rateLimitedRow['scheduled_at'], new DateTimeZone('UTC'))) > new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $suite->same(2, count($provider->calls));
        $retryWorker = new OutboundWorker($pdo, $provider, new MediaStorage($pdo));
        $retryWorker->run(10, new DateTimeImmutable((string) $rateLimitedRow['scheduled_at'], new DateTimeZone('UTC')));
        $rateLimitedSent = $pdo->query("SELECT status, provider_message_id FROM scheduled_messages WHERE id = " . (int) $rateLimitedRow['id'])->fetch();
        $suite->same('sent', $rateLimitedSent['status'] ?? null);
        $suite->same('immediate-rate-limit-retry-id', $rateLimitedSent['provider_message_id'] ?? null);
        $suite->same(3, count($provider->calls));

        $outbound = new OutboundService($pdo, new MediaStorage($pdo));
        $outbound->recordConsent(1, '15557654321', '15550001111', 'opted_out', 'STOP reply', 'Recipient opted out.', '192.0.2.20');
        $blocked = new Request('POST', '/app/outbound/message', [], [
            'sms_number' => '15557654321',
            'recipients' => '15550001111',
            'body' => 'Must be blocked for active opt-out',
            'scheduled_local' => '',
        ], [], '127.0.0.1', 'Immediate opt-out test');
        $controller->queueMessage($blocked);
        $suite->same(3, count($provider->calls));
        $suite->same(0, (int) $pdo->query("SELECT COUNT(*) FROM scheduled_messages WHERE body = 'Must be blocked for active opt-out'")->fetchColumn());

        $timezone = new DateTimeZone('Asia/Manila');
        $localNow = new DateTimeImmutable('now', $timezone);
        $quietStart = $localNow->modify('-1 hour')->format('H:i');
        $quietEnd = $localNow->modify('+1 hour')->format('H:i');
        $outbound->savePreferences(1, true, $quietStart, $quietEnd, 'Asia/Manila');
        $quiet = new Request('POST', '/app/outbound/message', [], [
            'sms_number' => '15557654321',
            'recipients' => '15551234567',
            'body' => 'Defer this unscheduled message during quiet hours',
            'scheduled_local' => '',
        ], [], '127.0.0.1', 'Immediate quiet-hours test');
        $controller->queueMessage($quiet);
        $quietRow = $pdo->query("SELECT status, scheduled_at FROM scheduled_messages WHERE body = 'Defer this unscheduled message during quiet hours' LIMIT 1")->fetch();
        $suite->same('queued', $quietRow['status'] ?? null);
        $suite->true((new DateTimeImmutable((string) $quietRow['scheduled_at'], new DateTimeZone('UTC'))) > new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $suite->same(3, count($provider->calls));
    } finally {
        $_SESSION = $savedSession;
    }
});

$suite->run('Inbox replies send immediately and retain the selected thread and validated filters', function () use ($suite): void {
    $pdo = phase4Database();
    $now = '2026-12-15T00:00:00Z';
    $pdo->prepare(
        'INSERT INTO sessions_cache (owner_user_id, ns_domain, session_id, remote, smsani, session_name, created_at, updated_at)
         VALUES (1, \'example.invalid\', \'reply-redirect-session\', \'15551234567\', \'15557654321\', \'Sam\', :created, :updated)'
    )->execute([':created' => $now, ':updated' => $now]);
    $pdo->prepare(
        'INSERT INTO consent_log (owner_user_id, sms_number, remote_number, consent_status, source, consent_text,
            occurred_at, retained_until)
         VALUES (1, \'15557654321\', \'15551234567\', \'opted_in\', \'test consent\', \'Permission recorded\', :occurred, :retained)'
    )->execute([':occurred' => $now, ':retained' => '2031-12-15T00:00:00Z']);

    $cursor = rtrim(strtr(base64_encode(json_encode([
        'timestamp' => '2026-12-14T23:59:00Z',
        'id' => 'reply-list-cursor',
    ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    $savedSession = $_SESSION;
    $_SESSION['user_id'] = 1;
    $_SESSION['auth_version'] = 1;
    $_SESSION['last_activity'] = time();
    $auth = new Auth($pdo, new Csrf());
    $provider = new FakeMessagingProvider();
    $provider->sendOutcomes = [['message-id' => 'reply-redirect-provider-message']];
    $controller = new OutboundController($pdo, $auth, new \SmsApp\Http\View(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views'), 'Test', $provider);
    $request = new Request('POST', '/app/outbound/message', [], [
        'session_id' => 'reply-redirect-session',
        'recipients' => '15551234567',
        'sms_number' => '15557654321',
        'body' => 'A reply from the inbox',
        'scheduled_local' => '',
        'return_to_inbox' => '1',
        'return_session' => 'reply-redirect-session',
        'return_folder' => 'inbox',
        'return_q' => 'account status',
        'return_status' => 'unread',
        'return_type' => 'mms',
        'return_cursor' => $cursor,
    ], [], '127.0.0.1', 'Inbox reply test');
    try {
        $response = $controller->queueMessage($request);
        $suite->same(303, $response->status);
        $location = (string) ($response->headers['Location'] ?? '');
        $suite->same('/app/inbox', parse_url($location, PHP_URL_PATH));
        parse_str((string) parse_url($location, PHP_URL_QUERY), $redirectParameters);
        $suite->same('reply-redirect-session', $redirectParameters['session'] ?? null);
        $suite->same('account status', $redirectParameters['q'] ?? null);
        $suite->same('inbox', $redirectParameters['folder'] ?? null);
        $suite->same('unread', $redirectParameters['status'] ?? null);
        $suite->same('mms', $redirectParameters['type'] ?? null);
        $suite->same($cursor, $redirectParameters['cursor'] ?? null);
        $replyRow = $pdo->query("SELECT status, provider_message_id FROM scheduled_messages WHERE session_id = 'reply-redirect-session' LIMIT 1")->fetch();
        $suite->same('sent', $replyRow['status'] ?? null);
        $suite->same('reply-redirect-provider-message', $replyRow['provider_message_id'] ?? null);
        $suite->same(1, count($provider->calls));
        $suite->same('A reply from the inbox', $provider->calls[0]['payload']['message'] ?? null);
        $suite->same(1, (int) $pdo->query("SELECT COUNT(*) FROM scheduled_messages WHERE session_id = 'reply-redirect-session'")->fetchColumn());
    } finally {
        $_SESSION = $savedSession;
    }
});

$suite->run('legacy linked media previews and downloads recheck owner conversation assignments', function () use ($suite): void {
    $pdo = phase4Database();
    $first = insertPhase5InboundMessage($pdo,1,'media-access-one','private','15550002222','15557654321');
    $second = insertPhase5InboundMessage($pdo,1,'media-access-two','private','15550002222','15550003333');
    $token = bin2hex(random_bytes(16)); $directory = Paths::path('storage','media','1');
    if (!is_dir($directory) && !mkdir($directory,0700,true) && !is_dir($directory)) throw new RuntimeException('Media fixture unavailable');
    $compressed = 'storage/media/1/'.$token.'-compressed.jpg'; $thumb = 'storage/media/1/'.$token.'-thumb.jpg';
    $path = Paths::path(...explode('/',$compressed)); $thumbPath = Paths::path(...explode('/',$thumb));
    file_put_contents($path,'image-content'); file_put_contents($thumbPath,'image-thumb');
    try {
        $insert = $pdo->prepare("INSERT INTO media (owner_user_id,message_id,original_name,mime_type,extension,original_path,compressed_path,thumbnail_path,original_size,compressed_size,sha256,created_at)
            VALUES (1,:message,'image.jpg','image/jpeg','jpg',:original,:compressed,:thumb,13,13,'fixture','now')");
        $insert->execute([':message'=>$first,':original'=>$compressed,':compressed'=>$compressed,':thumb'=>$thumb]); $direct = (int)$pdo->lastInsertId();
        $insert->execute([':message'=>null,':original'=>$compressed,':compressed'=>$compressed,':thumb'=>$thumb]); $linked = (int)$pdo->lastInsertId();
        $insert->execute([':message'=>null,':original'=>$compressed,':compressed'=>$compressed,':thumb'=>$thumb]); $draft = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO message_media (owner_user_id,message_id,media_id,created_at) VALUES (1,:message,:media,'now')")->execute([':message'=>$first,':media'=>$linked]);
        $media = new MediaStorage($pdo);
        $pdo->exec('PRAGMA query_only=ON');
        $suite->same('image-thumb',$media->preview(1,$direct)['bytes'] ?? null);
        $suite->same('image-content',$media->download(1,$linked)['bytes'] ?? null);
        $suite->same('image-thumb',$media->preview(1,$draft)['bytes'] ?? null); // legacy unlinked upload
        $suite->same(null,$media->preview(2,$direct));
        $pdo->beginTransaction();
        $suite->same('image-content',$media->download(1,$direct)['bytes'] ?? null);
        $suite->true($pdo->inTransaction()); $pdo->rollBack();
        $pdo->exec('PRAGMA query_only=OFF');
        // One inaccessible reference denies the same bytes even if another reference is permitted.
        $pdo->prepare("INSERT INTO message_media (owner_user_id,message_id,media_id,created_at) VALUES (1,:message,:media,'now')")->execute([':message'=>$second,':media'=>$linked]);
        $suite->same(null,$media->preview(1,$linked));
        $suite->same(null,$media->download(1,$linked));
        $pdo->prepare('DELETE FROM message_media WHERE message_id=:message AND media_id=:media')->execute([':message'=>$second,':media'=>$linked]);
        $pdo->exec("UPDATE messages SET deleted_at='now' WHERE id=$first");
        $suite->same(null,$media->preview(1,$direct));
        $suite->same(null,$media->download(1,$linked));
        $pdo->exec("UPDATE messages SET deleted_at=NULL WHERE id=$first; UPDATE sessions_cache SET remote_deleted_at='now' WHERE session_id='phase5-session-media-access-one'");
        $suite->same(null,$media->preview(1,$direct));
        $pdo->exec("UPDATE sessions_cache SET remote_deleted_at=NULL WHERE session_id='phase5-session-media-access-one'; DELETE FROM user_numbers WHERE user_id=1 AND sms_number_id=1");
        $suite->same(null,$media->preview(1,$direct));
        $suite->same(null,$media->download(1,$linked));
        $suite->same('image-thumb',$media->preview(1,$draft)['bytes'] ?? null);
        $pdo->exec("INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,1,'now');
            INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at)
            VALUES ('5557654321','example.invalid','alice','ambiguous',1,'now','now')");
        $suite->same(null,$media->preview(1,$direct));
        $pdo->exec("DELETE FROM sms_numbers WHERE ns_number='5557654321'; PRAGMA foreign_keys=OFF;");
        $pdo->prepare("INSERT INTO message_media (owner_user_id,message_id,media_id,created_at) VALUES (1,999999,:media,'now')")->execute([':media'=>$linked]);
        $pdo->exec('PRAGMA foreign_keys=ON');
        $suite->same(null,$media->preview(1,$linked)); // unresolved message is not treated as a draft
        $pdo->exec('DELETE FROM message_media WHERE message_id=999999');
        $suite->same('image-thumb',$media->preview(1,$linked)['bytes'] ?? null);
        $insertMessage = $pdo->prepare("INSERT INTO messages (owner_user_id,session_id,ns_message_id,direction,occurred_at,created_at,updated_at)
            VALUES (1,'phase5-session-media-access-one',:name,'inbound','now','now','now')");
        $insertLink = $pdo->prepare("INSERT INTO message_media (owner_user_id,message_id,media_id,created_at) VALUES (1,:message,:media,'now')");
        for ($i=0; $i<100; $i++) {
            $insertMessage->execute([':name'=>'media-cap-'.$i]);
            $insertLink->execute([':message'=>(int)$pdo->lastInsertId(),':media'=>$direct]);
        }
        $suite->same(null,$media->preview(1,$direct)); // 101 references exceeds bound
        $suite->same(false,$pdo->inTransaction());
    } finally { @unlink($path); @unlink($thumbPath); }
});

$suite->run('legacy conversation exports require current owner assignment in one snapshot', function () use ($suite): void {
    $pdo = phase4Database();
    insertPhase5InboundMessage($pdo,1,'export-assigned','private first','15550002222','15557654321');
    insertPhase5InboundMessage($pdo,1,'export-unassigned','private second','15550002222','15550003333');
    $exports = new ConversationExportService($pdo);
    $one = 'phase5-session-export-assigned'; $two = 'phase5-session-export-unassigned';
    $pdo->exec('PRAGMA query_only=ON');
    $snapshot = $exports->conversation(1,$one);
    $suite->same('private first',$snapshot['messages'][0]['text']);
    $suite->same(false,$pdo->inTransaction());
    $suite->throws(static fn () => $exports->conversation(1,$two));
    $suite->throws(static fn () => $exports->conversation(2,$one));
    $suite->throws(static fn () => $exports->zip(1,[$one,$two],'text'));
    $suite->same(false,$pdo->inTransaction());
    $pdo->beginTransaction();
    $suite->same('private first',$exports->conversation(1,$one)['messages'][0]['text']);
    $suite->throws(static fn () => $exports->zip(1,[$one,$two],'csv'));
    $suite->true($pdo->inTransaction());
    $pdo->rollBack();
    $pdo->exec('PRAGMA query_only=OFF');
    $pdo->exec('UPDATE sms_numbers SET active=0 WHERE id=1');
    $suite->same('private first',$exports->conversation(1,$one)['messages'][0]['text']); // inactive remains viewable
    $pdo->exec('DELETE FROM user_numbers WHERE user_id=1 AND sms_number_id=1');
    try {
        $exports->conversation(1,$one);
        throw new RuntimeException('Expected revoked access to fail');
    } catch (HttpException $e) { $suite->same(404,$e->status); $suite->same('conversation_not_found',$e->publicCode); }
    $suite->throws(static fn () => $exports->zip(1,[$one],'text'));
    $pdo->exec("INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,1,'now');
        UPDATE sessions_cache SET smsani='' WHERE session_id='phase5-session-export-assigned'");
    $suite->throws(static fn () => $exports->conversation(1,$one));
    $pdo->exec("UPDATE sessions_cache SET smsani='15557654321' WHERE session_id='phase5-session-export-assigned';
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at)
        VALUES ('5557654321','example.invalid','alice','duplicate',1,'now','now')");
    $suite->throws(static fn () => $exports->conversation(1,$one));
    $suite->same(2, (int) $pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn());
});

$suite->run('Phase 7 opt-in notifications include seven chronological messages and private conversation exports', function () use ($suite): void {
    $pdo = phase4Database();
    $now = '2026-12-15T00:00:00Z';
    $session = $pdo->prepare(
        'INSERT INTO sessions_cache (owner_user_id, ns_domain, session_id, remote, smsani, session_name, participants, created_at, updated_at)
         VALUES (1, :domain, :session_id, :remote, :sms, :name, :participants, :created, :updated)'
    );
    $session->execute([
        ':domain' => 'example.invalid',
        ':session_id' => 'phase7-group-session',
        ':remote' => '15551234567',
        ':sms' => '15557654321',
        ':name' => 'Build team',
        ':participants' => json_encode(['Alice', 'Bob', 'Carol'], JSON_THROW_ON_ERROR),
        ':created' => $now,
        ':updated' => $now,
    ]);
    $session->execute([
        ':domain' => 'example.invalid',
        ':session_id' => 'phase7-second-session',
        ':remote' => '15550001111',
        ':sms' => '15557654321',
        ':name' => 'Second conversation',
        ':participants' => json_encode(['Dana'], JSON_THROW_ON_ERROR),
        ':created' => $now,
        ':updated' => $now,
    ]);
    $insertMessage = $pdo->prepare(
        'INSERT INTO messages (owner_user_id, session_id, ns_message_id, direction, type, status, text,
            from_num, to_num, media_type, media_size, occurred_at, source, created_at, updated_at)
         VALUES (1, \'phase7-group-session\', :message_id, :direction, :type, :status, :text,
            :from_num, :to_num, :media_type, :media_size, :occurred_at, \'netsapiens\', :created_at, :updated_at)'
    );
    $messageIds = [];
    for ($index = 1; $index <= 8; $index++) {
        $direction = $index === 8 || $index % 2 === 1 ? 'inbound' : 'outbound';
        $timestamp = '2026-12-15T00:00:' . str_pad((string) $index, 2, '0', STR_PAD_LEFT) . 'Z';
        $insertMessage->execute([
            ':message_id' => 'phase7-message-' . $index,
            ':direction' => $direction,
            ':type' => 'sms',
            ':status' => $direction === 'inbound' ? 'received' : 'delivered',
            ':text' => $index === 1 ? 'oldest-outside-window' : ($index === 4 ? '=1+1' : 'Message ' . $index),
            ':from_num' => $direction === 'inbound' ? '15551234567' : '15557654321',
            ':to_num' => $direction === 'inbound' ? '15557654321' : '15551234567',
            ':media_type' => $index === 8 ? 'image/jpeg' : '',
            ':media_size' => $index === 8 ? 1234 : 0,
            ':occurred_at' => $timestamp,
            ':created_at' => $timestamp,
            ':updated_at' => $timestamp,
        ]);
        $messageIds[$index] = (int) $pdo->lastInsertId();
    }

    $pdo->prepare(
        "INSERT INTO users (username, email, password_hash, role, status, timezone, created_at, updated_at)
         VALUES ('phase7-other-owner', 'phase7-other-owner@example.invalid', 'test-hash', 'user', 'active', 'UTC', :created_at, :updated_at)"
    )->execute([':created_at' => $now, ':updated_at' => $now]);
    $suite->throws(static function () use ($pdo, $now, $messageIds): void {
        $insert = $pdo->prepare(
            "INSERT INTO smtp_notifications (owner_user_id, message_id, status, attempts, retry_count, next_attempt_at, created_at, updated_at)
             VALUES (1, :message_id, 'queued', 0, 0, :now, :now, :now)"
        );
        $insert->execute([':message_id' => $messageIds[2], ':now' => $now]);
    });
    $suite->throws(static function () use ($pdo, $now, $messageIds): void {
        $insert = $pdo->prepare(
            "INSERT INTO smtp_notifications (owner_user_id, message_id, status, attempts, retry_count, next_attempt_at, created_at, updated_at)
             VALUES (2, :message_id, 'queued', 0, 0, :now, :now, :now)"
        );
        $insert->execute([':message_id' => $messageIds[8], ':now' => $now]);
    });

    $notifications = new NotificationService($pdo);
    $suite->same(false, $notifications->queueForInbound(1, $messageIds[8]));
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM smtp_notifications')->fetchColumn());
    $notifications->savePreferences(1, true);
    $suite->same(true, $notifications->queueForInbound(1, $messageIds[8]));
    $suite->same(false, $notifications->queueForInbound(1, $messageIds[8]));
    $suite->same(false, $notifications->queueForInbound(2, $messageIds[8]));

    $mediaToken = bin2hex(random_bytes(16));
    $mediaDirectory = Paths::path('storage', 'media', '1');
    if (!is_dir($mediaDirectory) && !mkdir($mediaDirectory, 0700, true) && !is_dir($mediaDirectory)) {
        throw new RuntimeException('Could not create private media test directory.');
    }
    $relativeCompressed = 'storage/media/1/' . $mediaToken . '-compressed.jpg';
    $mediaPath = Paths::path(...explode('/', $relativeCompressed));
    $imageBytes = "\xFF\xD8\xFFphase7-test-jpeg";
    if (file_put_contents($mediaPath, $imageBytes, LOCK_EX) !== strlen($imageBytes)) {
        throw new RuntimeException('Could not create a private media test fixture.');
    }
    $mediaInsert = $pdo->prepare(
        'INSERT INTO media (owner_user_id, message_id, original_name, mime_type, extension, original_path,
            compressed_path, thumbnail_path, original_size, compressed_size, sha256, created_at)
         VALUES (1, :message_id, \'group-photo.png\', \'image/jpeg\', \'jpg\', :original_path,
            :compressed_path, :thumbnail_path, :size, :compressed_size, :sha256, :created_at)'
    );
    $mediaInsert->execute([
        ':message_id' => $messageIds[8],
        ':original_path' => 'storage/media/1/' . $mediaToken . '-original.jpg',
        ':compressed_path' => $relativeCompressed,
        ':thumbnail_path' => 'storage/media/1/' . $mediaToken . '-thumb.jpg',
        ':size' => strlen($imageBytes),
        ':compressed_size' => strlen($imageBytes),
        ':sha256' => hash('sha256', $imageBytes),
        ':created_at' => $now,
    ]);
    $mediaId = (int) $pdo->lastInsertId();

    try {
        $exports = new ConversationExportService($pdo);
        $snapshot = $exports->notificationSnapshot(1, $messageIds[8]);
        $suite->true(is_array($snapshot));
        $suite->same(['Alice', 'Bob', 'Carol'], $snapshot['participants'] ?? []);
        $suite->same(
            ['phase7-message-2', 'phase7-message-3', 'phase7-message-4', 'phase7-message-5', 'phase7-message-6', 'phase7-message-7', 'phase7-message-8'],
            array_column($snapshot['messages'] ?? [], 'ns_message_id')
        );
        $suite->same(7, count($snapshot['messages'] ?? []));
        $suite->same(1, count($snapshot['messages'][6]['media_files'] ?? []));

        $publicUrl = 'https://sms.example.invalid/smsapp';
        $plain = $exports->text($snapshot, $publicUrl);
        $suite->true(str_contains($plain, 'Participants: Alice, Bob, Carol'));
        $suite->true(str_contains($plain, 'Message 2') && str_contains($plain, 'Message 8'));
        $suite->same(false, str_contains($plain, 'oldest-outside-window'));
        $suite->true(str_contains($plain, $publicUrl . '/app/media/' . $mediaId . '/download'));
        $csv = $exports->csv($snapshot, $publicUrl);
        $suite->true(str_contains($csv, "'=1+1"));
        $suite->true(str_contains($csv, $publicUrl . '/app/media/' . $mediaId . '/download'));
        $pdf = $exports->pdf($snapshot, $publicUrl);
        $suite->true(str_starts_with($pdf, '%PDF-1.4'));
        $suite->true(str_contains($pdf, 'Build team'));

        $zip = $exports->zip(1, ['phase7-group-session'], 'text', $publicUrl);
        $suite->true(str_starts_with($zip['bytes'], "PK\x03\x04"));
        $header = unpack('Vsignature/vversion/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vuncompressed/vnamelen/vextralen', substr($zip['bytes'], 0, 30));
        $suite->true(is_array($header));
        $dataOffset = 30 + (int) $header['namelen'] + (int) $header['extralen'];
        $compressed = substr($zip['bytes'], $dataOffset, (int) $header['compressed']);
        $entry = (int) $header['method'] === 8 ? gzinflate($compressed) : $compressed;
        $suite->true(is_string($entry) && str_contains($entry, 'Message 8'));
        if (class_exists(ZipArchive::class)) {
            $zipPath = tempnam(sys_get_temp_dir(), 'smsapp-phase7-zip-');
            if (!is_string($zipPath) || file_put_contents($zipPath, $zip['bytes']) !== strlen($zip['bytes'])) {
                throw new RuntimeException('Could not validate the generated ZIP archive.');
            }
            $archive = new ZipArchive();
            if ($archive->open($zipPath) !== true) {
                @unlink($zipPath);
                throw new RuntimeException('The generated ZIP archive could not be opened.');
            }
            $suite->same('conversation-1.txt', $archive->getNameIndex(0));
            $suite->true(str_contains((string) $archive->getFromIndex(0), 'Message 8'));
            $archive->close();
            @unlink($zipPath);

            $multiZip = $exports->zip(1, ['phase7-group-session', 'phase7-second-session'], 'text', $publicUrl);
            $multiPath = tempnam(sys_get_temp_dir(), 'smsapp-phase7-multi-zip-');
            if (!is_string($multiPath) || file_put_contents($multiPath, $multiZip['bytes']) !== strlen($multiZip['bytes'])) {
                throw new RuntimeException('Could not validate the multi-conversation ZIP archive.');
            }
            try {
                $multiArchive = new ZipArchive();
                if ($multiArchive->open($multiPath) !== true) {
                    throw new RuntimeException('The multi-conversation ZIP archive could not be opened.');
                }
                $suite->same(2, $multiArchive->numFiles);
                $suite->same('conversation-1.txt', $multiArchive->getNameIndex(0));
                $suite->same('conversation-2.txt', $multiArchive->getNameIndex(1));
                $suite->true(str_contains((string) $multiArchive->getFromIndex(1), 'Second conversation'));
                $multiArchive->close();
            } finally {
                @unlink($multiPath);
            }

            $duplicateZip = $exports->zip(1, ['phase7-group-session', 'phase7-group-session'], 'text', $publicUrl);
            $duplicatePath = tempnam(sys_get_temp_dir(), 'smsapp-phase7-duplicate-zip-');
            if (!is_string($duplicatePath) || file_put_contents($duplicatePath, $duplicateZip['bytes']) !== strlen($duplicateZip['bytes'])) {
                throw new RuntimeException('Could not validate the duplicate-selection ZIP archive.');
            }
            try {
                $duplicateArchive = new ZipArchive();
                if ($duplicateArchive->open($duplicatePath) !== true) {
                    throw new RuntimeException('The duplicate-selection ZIP archive could not be opened.');
                }
                $suite->same(1, $duplicateArchive->numFiles);
                $duplicateArchive->close();
            } finally {
                @unlink($duplicatePath);
            }
        }
        $suite->throws(static fn () => $exports->conversation(2, 'phase7-group-session'));
        $suite->throws(static fn () => $exports->zip(1, ['phase7-group-session', 'not-a-session'], 'csv', $publicUrl));
        $suite->throws(static fn () => $exports->zip(1, array_map(static fn (int $number): string => 'session-' . $number, range(1, 21)), 'text', $publicUrl));

        $download = (new MediaStorage($pdo))->download(1, $mediaId);
        $suite->same($imageBytes, $download['bytes'] ?? null);
        $suite->same('group-photo.jpg', $download['filename'] ?? null);
        $suite->same(null, (new MediaStorage($pdo))->download(2, $mediaId));

        $contactService = new ContactsService($pdo, new FakeMessagingProvider());
        $contactService->createContact(1, phase6ContactInput([
            'first_name' => 'Taylor', 'last_name' => 'Example', 'work_phone' => '(555) 123-4567',
        ]), 'app_shared');
        $pdo->prepare('UPDATE messages SET text = :text WHERE id = :id')->execute([
            ':text' => '<script>alert("test")</script>\nNext line', ':id' => $messageIds[7],
        ]);
        $fakeSmtp = new FakeSmtpTransport();
        $fakeSmtp->failures = ['smtp_connect_failed'];
        $smtpSettings = [
            'host' => 'smtp.example.invalid', 'port' => 587, 'encryption' => 'starttls', 'username' => 'relay',
            'password' => 'secret', 'timeout' => 15, 'from_email' => 'sms@example.invalid', 'from_name' => 'SMSApp',
        ];
        $worker = new NotificationWorker($pdo, $exports, $fakeSmtp, $smtpSettings, $publicUrl);
        $retryCycle = $worker->run(1);
        $suite->same(1, $retryCycle['retried']);
        $suite->same('queued', $pdo->query('SELECT status FROM smtp_notifications WHERE message_id = ' . $messageIds[8])->fetchColumn());
        $suite->same(1, (int) $pdo->query('SELECT attempts FROM smtp_notifications WHERE message_id = ' . $messageIds[8])->fetchColumn());
        $releaseRetry = $pdo->prepare('UPDATE smtp_notifications SET next_attempt_at = :when WHERE message_id = :message');
        $releaseRetry->execute([':when' => '2000-01-01T00:00:00Z', ':message' => $messageIds[8]]);
        $successCycle = $worker->run(1);
        $suite->same(1, $successCycle['sent']);
        $suite->same('sent', $pdo->query('SELECT status FROM smtp_notifications WHERE message_id = ' . $messageIds[8])->fetchColumn());
        $suite->same(1, count($fakeSmtp->sent));
        $suite->true(str_contains($fakeSmtp->sent[0]['text'], 'Message 2'));
        $suite->true(str_contains($fakeSmtp->sent[0]['text'], 'Message 8'));
        $suite->true(str_contains($fakeSmtp->sent[0]['html'], 'Alice, Bob, Carol'));
        $suite->true(str_contains($fakeSmtp->sent[0]['html'], 'role="presentation"'));
        $suite->true(str_contains($fakeSmtp->sent[0]['html'], 'align="left"'));
        $suite->true(str_contains($fakeSmtp->sent[0]['html'], 'align="right"'));
        $suite->true(str_contains($fakeSmtp->sent[0]['html'], $publicUrl . '/app/inbox?session=phase7-group-session'));
        $suite->true(str_contains($fakeSmtp->sent[0]['html'], 'Open conversation'));
        $suite->true(str_contains($fakeSmtp->sent[0]['html'], 'You have a new message from'));
        $suite->true(str_contains($fakeSmtp->sent[0]['html'], 'Taylor Example'));
        $suite->true(str_contains($fakeSmtp->sent[0]['html'], '15551234567'));
        $suite->true(str_contains($fakeSmtp->sent[0]['html'], 'Sent to: 15557654321'));
        $suite->true(str_contains($fakeSmtp->sent[0]['html'], 'Received'));

        $suite->true(str_contains($fakeSmtp->sent[0]['html'], '&lt;script&gt;alert(&quot;test&quot;)&lt;/script&gt;'));
        $suite->true(!str_contains($fakeSmtp->sent[0]['html'], '<script>'));
        $suite->true(str_contains($fakeSmtp->sent[0]['html'], $publicUrl . '/app/media/' . $mediaId . '/download'));

        $deletedSessionMessage = $pdo->prepare(
            "INSERT INTO messages (owner_user_id, session_id, ns_message_id, direction, type, status, text, from_num, to_num,
                occurred_at, source, created_at, updated_at)
             VALUES (1, 'phase7-second-session', 'phase7-deleted-session-message', 'inbound', 'sms', 'received', 'Deleted session',
                '15550001111', '15557654321', '2026-12-15T00:00:10Z', 'netsapiens', :created_at, :updated_at)"
        );
        $deletedSessionMessage->execute([':created_at' => $now, ':updated_at' => $now]);
        $deletedSessionMessageId = (int) $pdo->lastInsertId();
        $suite->same(true, $notifications->queueForInbound(1, $deletedSessionMessageId));
        $pdo->exec("UPDATE sessions_cache SET local_deleted_at = '2026-12-15T00:00:11Z' WHERE session_id = 'phase7-second-session'");
        $suite->same(0, $worker->run(1)['claimed']);
        $suite->same('cancelled', $pdo->query('SELECT status FROM smtp_notifications WHERE message_id = ' . $deletedSessionMessageId)->fetchColumn());

        $newMessage = $pdo->prepare(
            "INSERT INTO messages (owner_user_id, session_id, ns_message_id, direction, type, status, text, from_num, to_num,
                occurred_at, source, created_at, updated_at)
             VALUES (1, 'phase7-group-session', 'phase7-uncertain-message', 'inbound', 'sms', 'received', 'Uncertain delivery test',
                '15551234567', '15557654321', '2026-12-15T00:00:09Z', 'netsapiens', :created_at, :updated_at)"
        );
        $newMessage->execute([':created_at' => $now, ':updated_at' => $now]);
        $uncertainMessageId = (int) $pdo->lastInsertId();
        $suite->same(true, $notifications->queueForInbound(1, $uncertainMessageId));
        $fakeSmtp->failures = ['smtp_delivery_uncertain'];
        $uncertainCycle = $worker->run(1);
        $suite->same(1, $uncertainCycle['uncertain']);
        $uncertainId = (int) $pdo->query('SELECT id FROM smtp_notifications WHERE message_id = ' . $uncertainMessageId)->fetchColumn();
        $suite->same('uncertain', $pdo->query('SELECT status FROM smtp_notifications WHERE id = ' . $uncertainId)->fetchColumn());
        $suite->same(0, $worker->run(1)['claimed']);
        $suite->throws(static fn () => $notifications->retry(1, $uncertainId, false));
        $suite->throws(static fn () => $notifications->retry(2, $uncertainId, true));
        $notifications->retry(1, $uncertainId, true);
        $suite->same('queued', $pdo->query('SELECT status FROM smtp_notifications WHERE id = ' . $uncertainId)->fetchColumn());
        $suite->same(1, (int) $pdo->query('SELECT retry_count FROM smtp_notifications WHERE id = ' . $uncertainId)->fetchColumn());
        $notifications->savePreferences(1, false);
        $suite->same('cancelled', $pdo->query('SELECT status FROM smtp_notifications WHERE id = ' . $uncertainId)->fetchColumn());
    } finally {
        @unlink($mediaPath);
        $entries = @scandir($mediaDirectory);
        if (is_array($entries) && count($entries) === 2) {
            @rmdir($mediaDirectory);
        }
    }
});

$suite->run('Phase 7 SMTP configuration requires a canonical secure URL and encrypted credential preservation', function () use ($suite): void {
    $current = SettingsRepository::defaults();
    $current['smtp']['password'] = 'preserve-smtp-secret';
    $input = [
        'app_name' => 'SMSApp', 'timezone' => 'Asia/Manila', 'public_url' => 'https://sms.example.invalid/smsapp',
        'smtp_enabled' => '1', 'smtp_host' => 'smtp.example.invalid', 'smtp_port' => '587',
        'smtp_encryption' => 'starttls', 'smtp_username' => 'relay-user', 'smtp_password' => '',
        'smtp_from_email' => 'sms@example.invalid', 'smtp_from_name' => 'SMSApp', 'smtp_timeout' => '15',
        'base_url' => '', 'api_version_path' => '/ns-api/v2', 'auth_mode' => 'api_key', 'verify_tls' => '1',
        'connect_timeout' => '5', 'request_timeout' => '20', 'rate_limit_per_minute' => '60',
        'api_key' => '', 'client_secret' => '', 'password' => '', 'client_id' => '', 'username' => '',
        'default_domain' => '', 'reseller' => '',
    ];
    $valid = (new SettingsValidator())->validate($input, $current);
    $suite->same([], $valid['errors']);
    $suite->same(true, $valid['settings']['smtp']['enabled']);
    $suite->same('preserve-smtp-secret', $valid['settings']['smtp']['password']);
    $badHost = (new SettingsValidator())->validate(array_replace($input, ['smtp_host' => 'https://smtp.example.invalid']), $current);
    $suite->true(in_array('Enter a valid SMTP hostname or IP address without a scheme or path.', $badHost['errors'], true));
    $missingSecureUrl = (new SettingsValidator())->validate(array_replace($input, ['public_url' => '']), $current);
    $suite->true(in_array('Set the canonical HTTPS app URL before enabling email notifications with secure links.', $missingSecureUrl['errors'], true));
    $httpWithSmtp = (new SettingsValidator())->validate(array_replace($input, ['public_url' => 'http://sms.example.invalid']), $current);
    $suite->true(in_array('Set the canonical HTTPS app URL before enabling email notifications with secure links.', $httpWithSmtp['errors'], true));
    $invalidPort = (new SettingsValidator())->validate(array_replace($input, ['smtp_port' => '65536']), $current);
    $suite->true(in_array('Enter a valid SMTP port from 1 to 65535.', $invalidPort['errors'], true));
});

$suite->run('request form lists are bounded and retain only scalar selection values', function () use ($suite): void {
    $request = new Request('POST', '/app/conversations/export/zip', [], [], [], '', '', listForm: ['session_ids' => ['session-a', 'session-b']]);
    $suite->same(['session-a', 'session-b'], $request->postList('session_ids', 20, 255));
    $suite->throws(static fn () => (new Request('POST', '/', [], [], [], '', '', listForm: ['session_ids' => [['nested']]]))->postList('session_ids'));
    $tooMany = array_map(static fn (int $number): string => 'session-' . $number, range(1, 21));
    $suite->throws(static fn () => (new Request('POST', '/', [], [], [], '', '', listForm: ['session_ids' => $tooMany]))->postList('session_ids', 20, 255));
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

$suite->run('outbound workspace renders distinct task views and polished consent records', function () use ($suite): void {
    $pdo = phase4Database();
    (new OutboundService($pdo, new MediaStorage($pdo)))->recordConsent(
        1,
        '15557654321',
        '16465885860',
        'opted_in',
        'verbal',
        'Permission recorded',
        '192.0.2.20'
    );
    $savedSession = $_SESSION;
    $_SESSION['user_id'] = 1;
    $_SESSION['auth_version'] = 1;
    $_SESSION['last_activity'] = time();
    try {
        $controller = new OutboundController(
            $pdo,
            new Auth($pdo, new Csrf()),
            new \SmsApp\Http\View(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views'),
            'Test',
            new FakeMessagingProvider()
        );
        $render = static fn (string $view): string => $controller->index(new Request(
            'GET',
            '/app/outbound',
            ['view' => $view],
            [],
            [],
            '127.0.0.1',
            'Outbound workspace view test'
        ))->body;

        $compose = $render('compose');
        $suite->true(str_contains($compose, 'data-outbound-mode-trigger="single"'));
        $suite->true(str_contains($compose, 'Upload CSV'));
        $suite->true(str_contains($compose, 'Drag and drop an image'));
        $suite->true(!str_contains($compose, 'id="consent"'));
        $suite->true(!str_contains($compose, 'id="scheduled"'));

        $queue = $render('queue');
        $suite->true(str_contains($queue, 'id="scheduled"'));
        $suite->true(str_contains($queue, 'id="campaign-controls"'));
        $suite->true(!str_contains($queue, 'id="compose"'));

        $consent = $render('consent');
        $suite->true(str_contains($consent, '+1 (646) 588-5860'));
        $suite->true(str_contains($consent, 'consent-status-badge is-opted-in'));
        $suite->true(str_contains($consent, 'verbal'));
        $suite->true(!str_contains($consent, 'id="compose"'));
        $suite->true(!str_contains($consent, 'id="scheduled"'));
        $suite->true(!str_contains($consent, '15557654321 · 15557654321'));

        $automation = $render('automation');
        $suite->true(str_contains($automation, 'id="preferences"'));
        $suite->true(str_contains($automation, 'id="auto-replies"'));
        $suite->true(!str_contains($automation, 'id="consent"'));
    } finally {
        $_SESSION = $savedSession;
    }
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

    $withoutRecordedOptIn = $service->createScheduledMessage(
        1, '15557654321', ['15559990000'], 'No recorded opt-in required', null, null, '', $service->preferences(1)
    );
    $suite->true((int) $withoutRecordedOptIn['id'] > 0);
    $service->recordConsent(1, '15557654321', '15559990001', 'opted_out', 'STOP reply', 'Recipient asked not to receive messages.', '192.0.2.20');
    $suite->throws(static fn () => $service->createScheduledMessage(
        1, '15557654321', ['15559990001'], 'Opted-out recipient remains blocked', null, null, '', $service->preferences(1)
    ));
    $service->recordConsent(1, '15557654321', '15559990002', 'revoked', 'Permission revoked', 'Recipient withdrew permission.', '192.0.2.20');
    $suite->throws(static fn () => $service->createScheduledMessage(
        1, '15557654321', ['15559990002'], 'Revoked recipient remains blocked', null, null, '', $service->preferences(1)
    ));
});

$suite->run('interactive queue snapshots sender without guessing old or automated messages', function () use ($suite): void {
    $pdo = phase4Database();
    $media = new MediaStorage($pdo);
    $service = new OutboundService($pdo, $media);
    $prefs = $service->preferences(1);
    $created = $service->createScheduledMessage(1, '15557654321', ['15551234567'], 'Interactive message', null, null, '', $prefs, 1);
    $row = $pdo->query('SELECT * FROM scheduled_messages WHERE id = ' . (int) $created['id'])->fetch();
    $suite->same(1, (int) $row['initiated_by_user_id']);
    $suite->same('outbound-owner', $row['initiated_by_username']);
    $unknown = $service->createScheduledMessage(1, '15557654321', ['15551234567'], 'Unknown source', null, null, '', $prefs);
    $rowUnknown = $pdo->query('SELECT initiated_by_user_id, initiated_by_username FROM scheduled_messages WHERE id = ' . (int) $unknown['id'])->fetch();
    $suite->same(null, $rowUnknown['initiated_by_user_id']);
    $suite->same(null, $rowUnknown['initiated_by_username']);
    $suite->throws(static fn () => $service->createScheduledMessage(1, '15557654321', ['15551234567'], 'Wrong actor', null, null, '', $prefs, 2));
    $pdo->exec("UPDATE users SET username = 'renamed', status = 'disabled' WHERE id = 1");
    $suite->same('outbound-owner', $pdo->query('SELECT initiated_by_username FROM scheduled_messages WHERE id = ' . (int) $created['id'])->fetchColumn());
    $suite->throws(static fn () => $service->createScheduledMessage(1, '15557654321', ['15551234567'], 'Disabled sender', null, null, '', $prefs, 1));
    // Exercise the legacy MMS split, which must copy the original snapshot.
    $pdo->exec("UPDATE scheduled_messages SET status='claimed', claim_token='claim', attachment_ids_json='[1]', message_type='mms' WHERE id = " . (int) $created['id']);
    $job = $pdo->query('SELECT * FROM scheduled_messages WHERE id = ' . (int) $created['id'])->fetch();
    $worker = new OutboundWorker($pdo, new FakeMessagingProvider(), $media);
    $method = new ReflectionMethod($worker, 'separateLegacyScheduledMmsText');
    $method->invoke($worker, $job, new DateTimeImmutable('now', new DateTimeZone('UTC')));
    $child = $pdo->query('SELECT initiated_by_user_id, initiated_by_username FROM scheduled_messages WHERE depends_on_id = ' . (int) $created['id'])->fetch();
    $suite->same(1, (int) $child['initiated_by_user_id']);
    $suite->same('outbound-owner', $child['initiated_by_username']);
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('reply sender suggestion requires one unambiguous assigned cached-number match', function () use ($suite): void {
    $senders = [['ns_number'=>'15550003333','label'=>'Other'],['ns_number'=>'15557654321','label'=>'Support']];
    $suggest = static fn (string $number, array $choices): ?string => \SmsApp\Messaging\ReplySenderSuggestion::forSession($number, $choices);
    $suite->same('15557654321', $suggest('+1 (555) 765-4321', $senders));
    $suite->same('15557654321', $suggest('5557654321', $senders));
    $suite->same(null, $suggest('', $senders));
    $suite->same(null, $suggest('identity-not-number', $senders));
    $suite->same(null, $suggest('15551111111', $senders));
    $suite->same(null, $suggest('15557654321', []));
    $suite->same(null, $suggest('15557654321', array_merge($senders, [['ns_number'=>'5557654321','label'=>'Collision']])));
    $suite->same(null, $suggest('15557654321', array_merge($senders, [['ns_number'=>'15557654321','label'=>'Duplicate']])));
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO sessions_cache (owner_user_id,ns_domain,session_id,remote,smsani,created_at,updated_at)
        VALUES (1,'example.invalid','reply-suggestion','15551234567','+1 (555) 765-4321','now','now')");
    $outbound = new OutboundService($pdo, new MediaStorage($pdo));
    $context = $outbound->composeFromSession(1,'reply-suggestion');
    $suite->same('+1 (555) 765-4321', $context['cached_sms_number']);
    $suite->same('15557654321', $suggest($context['cached_sms_number'], $outbound->senderNumbers(1)));
    $suite->same(null, $outbound->composeFromSession(2,'reply-suggestion'));
});

$suite->run('reply composer renders suggested or explicit sender selection without changing ordinary compose', function () use ($suite): void {
    $render = static function (string $session, ?string $suggestion): string {
        $senders = [['ns_number'=>'15550003333','label'=>'Other'],['ns_number'=>'15557654321','label'=>'Support']];
        $prefillSessionId = $session;
        $prefillRecipients = '15551234567';
        $replySenderSuggestion = $suggestion;
        $activeView = 'compose'; $activeComposerMode = 'single';
        $preferences = ['timezone'=>'UTC']; $csrfToken = 'test'; $timezones = ['UTC'];
        ob_start();
        require dirname(__DIR__) . '/app/views/outbound.php';
        return (string) ob_get_clean();
    };
    $html = $render('reply-session','15557654321');
    preg_match('/<select id="message_sender".*?<\\/select>/s', $html, $match);
    $suite->true(isset($match[0]) && str_contains($match[0], 'value="15557654321" selected'));
    $suite->true(!str_contains($match[0], 'Choose a sender number'));
    $suite->true(str_contains($html, 'Suggested from the cached conversation number'));
    $html = $render('reply-session',null);
    preg_match('/<select id="message_sender".*?<\\/select>/s', $html, $match);
    $suite->true(isset($match[0]) && str_contains($match[0], 'value="" selected disabled'));
    $suite->true(str_contains($match[0], 'aria-describedby="message-sender-help"'));
    $suite->true(str_contains($html, 'no unique assigned match'));
    $html = $render('',null);
    preg_match('/<select id="message_sender".*?<\\/select>/s', $html, $match);
    $suite->true(isset($match[0]) && str_contains($match[0], 'value="15550003333" selected'));
    $suite->true(!str_contains($match[0], 'Choose a sender number'));
});

$suite->run('inbox and outbound reply pages suggest only the matching assigned sender', function () use ($suite): void {
    $pdo = phase4Database();
    (new Seeder())->seedFirstUser($pdo, 1);
    $pdo->exec("INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at)
        VALUES ('15550003333','example.invalid','alice','A other',1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,2,'now');
        INSERT INTO sessions_cache (owner_user_id,ns_domain,session_id,remote,smsani,created_at,updated_at)
        VALUES (1,'example.invalid','sender-ui','15551234567','+1 (555) 765-4321','now','now')");
    $savedSession = $_SESSION ?? [];
    try {
        $_SESSION = ['user_id'=>1, 'auth_version'=>1, 'last_activity'=>time()];
        $auth = new Auth($pdo, new Csrf());
        $provider = new FakeMessagingProvider();
        // The processor is never invoked by either GET route in this test.
        $processor = (new ReflectionClass(\SmsApp\Messaging\WebhookEventProcessor::class))->newInstanceWithoutConstructor();
        $sync = new MessageSyncService($pdo, $provider, $processor);
        $media = new MediaStorage($pdo);
        $view = new View(dirname(__DIR__) . '/app/views');
        $inbox = new InboxController(new InboxService($pdo,$media), new OutboundService($pdo,$media), $sync, $auth, $view, 'Test');
        $outbound = new OutboundController($pdo, $auth, $view, 'Test', $provider);
        $request = new Request('GET','/app/inbox',['session'=>'sender-ui'],[],[],'127.0.0.1','test');
        $compose = new Request('GET','/app/outbound',['session'=>'sender-ui'],[],[],'127.0.0.1','test');
        $inboxHtml = $inbox->index($request)->body;
        preg_match('/<select class="inbox-reply-sender".*?<\\/select>/s', $inboxHtml, $match);
        $suite->true(isset($match[0]) && str_contains($match[0], 'value="15557654321" selected'));
        $outboundHtml = $outbound->index($compose)->body;
        $suite->true(str_contains($outboundHtml, 'Cached conversation number (normalized): <strong>15557654321</strong>'));
        preg_match('/<select id="message_sender".*?<\\/select>/s', $outboundHtml, $match);
        $suite->true(isset($match[0]) && str_contains($match[0], 'value="15557654321" selected'));
        $pdo->exec("UPDATE sessions_cache SET smsani='' WHERE session_id='sender-ui'");
        $inboxHtml = $inbox->index($request)->body;
        preg_match('/<select class="inbox-reply-sender".*?<\\/select>/s', $inboxHtml, $match);
        $suite->true(isset($match[0]) && str_contains($match[0], 'value="" selected disabled'));
        $suite->true(str_contains($inboxHtml, 'no unique assigned match'));
        $suite->true(str_contains($inboxHtml, 'A different sender may appear in another conversation.'));
        $outboundHtml = $outbound->index($compose)->body;
        preg_match('/<select id="message_sender".*?<\\/select>/s', $outboundHtml, $match);
        $suite->true(isset($match[0]) && str_contains($match[0], 'value="" selected disabled'));
        $suite->true(str_contains($outboundHtml, 'Cached conversation number (normalized): <strong>Unavailable</strong>'));
        $suite->true(str_contains($outboundHtml, 'A different sender may appear in another conversation.'));
        $pdo->exec("UPDATE sessions_cache SET smsani='<script>alert(1)</script>' WHERE session_id='sender-ui'");
        $outboundHtml = $outbound->index($compose)->body;
        $suite->true(str_contains($outboundHtml, 'Cached conversation number (normalized): <strong>Unavailable</strong>'));
        $suite->true(!str_contains($outboundHtml, '<script>alert(1)</script>'));
        $suite->same([], $provider->calls);
        $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM scheduled_messages')->fetchColumn());
    } finally { $_SESSION = $savedSession; }
});

$suite->run('reply with a different assigned sender preserves the requested sender and session in the fake provider call', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at)
        VALUES ('15550003333','example.invalid','alice','second',1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,2,'now');
        INSERT INTO sessions_cache (owner_user_id,ns_domain,session_id,remote,smsani,created_at,updated_at)
        VALUES (1,'example.invalid','different-sender-session','15551234567','15557654321','now','now')");
    $media = new MediaStorage($pdo);
    $outbound = new OutboundService($pdo, $media);
    $provider = new FakeMessagingProvider();
    $created = $outbound->createScheduledMessage(1,'15550003333',['15551234567'],'fixture message',null,
        'different-sender-session','',$outbound->preferences(1));
    $result = (new OutboundWorker($pdo,$provider,$media))->sendScheduledMessageImmediately(1,(int) $created['id']);
    $suite->same('sent', $result['status'] ?? null); // fake acceptance only
    $suite->same(1, count($provider->calls));
    $suite->same('different-sender-session', $provider->calls[0]['id']);
    $suite->same('15550003333', $provider->calls[0]['payload']['from-number']);
    $suite->same('15551234567', $provider->calls[0]['payload']['destination']);
    $suite->same('different-sender-session', $pdo->query('SELECT session_id FROM scheduled_messages')->fetchColumn());
});

$suite->run('reply sender impact compares current owner sessions without changing queued work', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at)
        VALUES ('reply-other','reply-other@example.invalid','hash','user','active','now','now');
        INSERT INTO sessions_cache (owner_user_id,ns_domain,session_id,smsani,created_at,updated_at) VALUES
        (1,'example.invalid','impact-match','+1 (555) 765-4321','now','now'),
        (1,'example.invalid','impact-other','15550003333','now','now'),
        (1,'example.invalid','impact-invalid','','now','now'),
        (2,'example.invalid','other-owner','15557654321','now','now');
        INSERT INTO scheduled_messages (owner_user_id,sms_number,recipient_number,body,scheduled_at,timezone,status,session_id,compliance_kind,created_at,updated_at) VALUES
        (1,'15557654321','15550002222','private','now','UTC','queued','impact-match',NULL,'now','now'),
        (1,'15557654321','15550002222','private','now','UTC','claimed','impact-other','help','now','now'),
        (1,'15557654321','15550002222','private','now','UTC','queued','impact-invalid',NULL,'now','now'),
        (1,'15557654321','15550002222','private','now','UTC','queued','other-owner',NULL,'now','now'),
        (1,'15557654321','15550002222','private','now','UTC','sent','impact-other',NULL,'now','now'),
        (1,'15557654321','15550002222','private','now','UTC','failed',NULL,NULL,'now','now'),
        (1,'15557654321','15550002222','private','now','UTC','queued','',NULL,'now','now')");
    $pdo->exec('PRAGMA query_only=ON');
    $pdo->beginTransaction();
    $result = (new \SmsApp\Messaging\ReplySenderImpact($pdo))->inspect();
    $pdo->commit();
    $suite->same(7, $result['jobs_total']);
    $suite->same(2, $result['jobs_without_session']);
    $suite->same(5, $result['jobs_with_session']);
    $suite->same(1, $result['session_jobs_missing_session']);
    $suite->same(1, $result['session_jobs_invalid_number']);
    $suite->same(1, $result['session_jobs_matching_number']);
    $suite->same(2, $result['session_jobs_different_number']);
    $suite->same(4, $result['active_session_jobs']);
    $suite->same(1, $result['active_missing_session']);
    $suite->same(1, $result['active_invalid_number']);
    $suite->same(1, $result['active_matching_number']);
    $suite->same(1, $result['active_different_number']);
    $suite->same(1, $result['active_automatic_or_compliance_jobs']);
    $suite->same(false, $pdo->inTransaction());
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
        1, '15557654321', ['15551234567', '15557654322', '15559990000'], 'Group update', null, null, '', $preferences
    );
    $suite->same(3, $queued['recipient_count']);
    $suite->same('sms', $queued['message_type']);

    $provider = new FakeMessagingProvider();
    $provider->sendOutcomes = [['message-id' => 'provider-scheduled-group']];
    $worker = new OutboundWorker($outboundPdo, $provider, $media);
    $due = (new DateTimeImmutable($queued['scheduled_at'], new DateTimeZone('UTC')))->modify('+2 seconds');
    $result = $worker->run(10, $due);
    $suite->same(1, $result['sent']);
    $suite->same(['15551234567', '15557654322', '15559990000'], $provider->calls[0]['payload']['destination'] ?? null);
    $worker->run(10, $due);
    $suite->same(1, count($provider->calls));
    $status = $outboundPdo->query('SELECT status, provider_message_id FROM scheduled_messages WHERE id = ' . (int) $queued['id'])->fetch();
    $suite->same('sent', $status['status'] ?? null);
    $suite->same('provider-scheduled-group', $status['provider_message_id'] ?? null);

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
    foreach (['15551234567', '15557654322'] as $number) {
        $service->recordConsent(1, '15557654321', $number, 'opted_in', 'web form', 'User accepted SMS notices.', '192.0.2.20');
    }
    $preferences = $service->preferences(1);
    $suite->throws(static fn () => $service->createCampaign(
        1, 'Missing authorization confirmation', '15557654321', ['15559990000'], 'Campaign update', null, '', 30, false, $preferences
    ));
    $campaign = $service->createCampaign(
        1, 'Launch notice', '15557654321', ['15559990000', '15551234567', '15557654322'], 'Campaign update', null, '', 30, true, $preferences
    );
    $provider = new FakeMessagingProvider();
    $provider->sendOutcomes = [
        ['id' => 'provider-campaign-unrecorded-opt-in'],
        ['id' => 'provider-campaign-recipient'],
    ];
    $worker = new OutboundWorker($outboundPdo, $provider, $media);
    $firstDue = (new DateTimeImmutable($campaign['scheduled_at'], new DateTimeZone('UTC')))->modify('+2 seconds');
    $first = $worker->run(10, $firstDue);
    $suite->same(1, $first['sent']);
    $suite->same(1, count($provider->calls));
    $suite->same('15559990000', $provider->calls[0]['payload']['destination'] ?? null);
    $campaignRecipientProviderId = $outboundPdo->query(
        'SELECT provider_message_id FROM campaign_recipients WHERE campaign_id = ' . (int) $campaign['id'] . " AND recipient_number = '15559990000' AND status = 'sent'"
    )->fetchColumn();
    $suite->same('provider-campaign-unrecorded-opt-in', $campaignRecipientProviderId);
    $worker->run(10, $firstDue);
    $suite->same(1, count($provider->calls));
    $service->recordConsent(1, '15557654321', '15557654322', 'opted_out', 'STOP reply', 'Recipient asked not to receive messages.', '192.0.2.20');
    $secondDue = $firstDue->modify('+2 seconds');
    $second = $worker->run(10, $secondDue);
    $suite->same(1, $second['sent']);
    $suite->same(2, count($provider->calls));
    $suite->same('15551234567', $provider->calls[1]['payload']['destination'] ?? null);
    $thirdDue = $secondDue->modify('+2 seconds');
    $third = $worker->run(10, $thirdDue);
    $suite->same(1, $third['failed']);
    $suite->same(2, count($provider->calls));
    $recipientStatuses = $outboundPdo->query('SELECT status FROM campaign_recipients WHERE campaign_id = ' . (int) $campaign['id'] . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    $suite->same(['sent', 'sent', 'opted_out'], $recipientStatuses);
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
    $claimRecipient->execute([':token' => $inFlightToken, ':now' => gmdate('Y-m-d\TH:i:s\Z'), ':id' => (int) $paused['id']]);
    $suite->throws(static fn () => $service->controlCampaign(1, (int) $paused['id'], 'resume'));
    $outboundPdo->prepare("UPDATE campaign_recipients SET status = 'queued', claim_token = NULL, claimed_at = NULL WHERE campaign_id = :id")
        ->execute([':id' => (int) $paused['id']]);
    $outboundPdo->prepare('UPDATE campaigns SET claim_token = NULL WHERE id = :id')->execute([':id' => (int) $paused['id']]);
    $service->controlCampaign(1, (int) $paused['id'], 'resume');
    $resumeDue = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+3 seconds');
    $worker->run(10, $resumeDue);
    $suite->same($before + 1, count($provider->calls));
});

$suite->run('campaign MMS media and typed text use separate provider requests without unsafe part retries', function () use ($suite): void {
    $pdo = phase4Database();
    $directory = Paths::path('storage', 'media', '1');
    $createdDirectory = !is_dir($directory);
    if ($createdDirectory && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Private test media directory could not be created.');
    }
    $token = bin2hex(random_bytes(16));
    $compressedPath = Paths::path('storage', 'media', '1', $token . '-compressed.jpg');
    $thumbnailPath = Paths::path('storage', 'media', '1', $token . '-thumb.jpg');
    $compressedBytes = 'campaign-compressed-image';
    $thumbnailBytes = 'campaign-thumbnail-image';
    if (file_put_contents($compressedPath, $compressedBytes, LOCK_EX) !== strlen($compressedBytes)
        || file_put_contents($thumbnailPath, $thumbnailBytes, LOCK_EX) !== strlen($thumbnailBytes)) {
        @unlink($compressedPath);
        @unlink($thumbnailPath);
        throw new RuntimeException('Private test media files could not be written.');
    }
    try {
        $now = gmdate('Y-m-d\\TH:i:s\\Z');
        $mediaInsert = $pdo->prepare(
            'INSERT INTO media (owner_user_id, original_name, mime_type, extension, original_path, compressed_path,
                thumbnail_path, original_size, compressed_size, width, height, sha256, created_at)
             VALUES (1, \'campaign-image.jpg\', \'image/jpeg\', \'jpg\', :original_path, :compressed_path,
                :thumbnail_path, :size, :size, 320, 240, :sha256, :created_at)'
        );
        $mediaInsert->execute([
            ':original_path' => 'storage/media/1/' . $token . '-original.jpg',
            ':compressed_path' => 'storage/media/1/' . $token . '-compressed.jpg',
            ':thumbnail_path' => 'storage/media/1/' . $token . '-thumb.jpg',
            ':size' => strlen($compressedBytes),
            ':sha256' => hash('sha256', $compressedBytes),
            ':created_at' => $now,
        ]);
        $mediaId = (int) $pdo->lastInsertId();
        $media = new MediaStorage($pdo);
        $service = new OutboundService($pdo, $media);
        $campaign = $service->createCampaign(
            1,
            'Split MMS campaign',
            '15557654321',
            ['15551234567'],
            'Campaign text and photo',
            $mediaId,
            '',
            60,
            true,
            $service->preferences(1)
        );
        $provider = new FakeMessagingProvider();
        $provider->sendOutcomes = [
            ['message-id' => 'campaign-mms-provider-id'],
            ['message-id' => 'campaign-sms-provider-id'],
        ];
        $worker = new OutboundWorker($pdo, $provider, $media);
        $due = (new DateTimeImmutable($campaign['scheduled_at'], new DateTimeZone('UTC')))->modify('+2 seconds');
        $result = $worker->run(10, $due);
        $suite->same(1, $result['sent']);
        $suite->same(2, count($provider->calls));
        $mms = $provider->calls[0]['payload'] ?? [];
        $sms = $provider->calls[1]['payload'] ?? [];
        $suite->same('mms', $mms['type'] ?? null);
        $suite->true(!isset($mms['message']));
        $suite->same('sms', $sms['type'] ?? null);
        $suite->same('Campaign text and photo', $sms['message'] ?? null);
        $suite->true(!isset($sms['data']));
        $recipient = $pdo->query('SELECT status, provider_message_id FROM campaign_recipients WHERE campaign_id = ' . (int) $campaign['id'])->fetch();
        $suite->same('sent', $recipient['status'] ?? null);
        $suite->same('campaign-mms-provider-id', $recipient['provider_message_id'] ?? null);

        $partialCampaign = $service->createCampaign(
            1,
            'Split MMS rate limit',
            '15557654321',
            ['15557654322'],
            'Second text and photo',
            $mediaId,
            '',
            60,
            true,
            $service->preferences(1)
        );
        $provider->sendOutcomes = [
            ['message-id' => 'partial-campaign-mms-id'],
            new NetSapiensException('rate_limited', 429, true),
        ];
        $partialDue = (new DateTimeImmutable($partialCampaign['scheduled_at'], new DateTimeZone('UTC')))->modify('+2 seconds');
        $partial = $worker->run(10, $partialDue);
        $suite->same(1, $partial['failed']);
        $suite->same(4, count($provider->calls));
        $partialRow = $pdo->query('SELECT status, last_error_code, provider_message_id FROM campaign_recipients WHERE campaign_id = ' . (int) $partialCampaign['id'])->fetch();
        $suite->same('failed', $partialRow['status'] ?? null);
        $suite->same('rate_limited', $partialRow['last_error_code'] ?? null);
        $suite->same('partial-campaign-mms-id', $partialRow['provider_message_id'] ?? null);
        $worker->run(10, $partialDue->modify('+1 minute'));
        $suite->same(4, count($provider->calls));
    } finally {
        @unlink($compressedPath);
        @unlink($thumbnailPath);
        if ($createdDirectory) {
            $entries = @scandir($directory);
            if (is_array($entries) && count($entries) <= 2) {
                @rmdir($directory);
            }
        }
    }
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
    $suite->true((int) ($record['compressed_size'] ?? 0) > 0 && (int) $record['compressed_size'] <= 5_000_000);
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
    $suite->same(2, count($queued['parts'] ?? []));
    // Simulate a row created before text-plus-image messages were split into separate jobs.
    $legacyUpdate = $imagePdo->prepare("UPDATE scheduled_messages SET body = 'Image update', message_type = 'mms' WHERE id = :id");
    $legacyUpdate->execute([':id' => (int) $queued['id']]);
    $deleteLegacyTextPart = $imagePdo->prepare('DELETE FROM scheduled_messages WHERE id = :id');
    $deleteLegacyTextPart->execute([':id' => (int) $queued['parts'][1]['id']]);
    $provider = new FakeMessagingProvider();
    $provider->sendOutcomes = [
        ['message-id' => 'image-update-mms'],
        ['message-id' => 'image-update-sms'],
    ];
    $worker = new OutboundWorker($imagePdo, $provider, $media);
    $due = (new DateTimeImmutable($queued['scheduled_at'], new DateTimeZone('UTC')))->modify('+2 seconds');
    $result = $worker->run(10, $due);
    $suite->same(2, $result['sent']);
    $suite->same(2, count($provider->calls));
    $mmsPayload = $provider->calls[0]['payload'] ?? [];
    $smsPayload = $provider->calls[1]['payload'] ?? [];
    $suite->same('mms', $mmsPayload['type'] ?? null);
    $suite->true(!isset($mmsPayload['message']));
    $suite->same('image/jpeg', $mmsPayload['mime-type'] ?? null);
    $decoded = base64_decode((string) ($mmsPayload['data'] ?? ''), true);
    $suite->same($attachment['bytes'] ?? null, $decoded);
    $suite->same(strlen((string) $decoded), $mmsPayload['size'] ?? null);
    $suite->same('sms', $smsPayload['type'] ?? null);
    $suite->same('Image update', $smsPayload['message'] ?? null);
    $suite->true(!isset($smsPayload['data']));
    $suite->same(2, count($queued['parts'] ?? []));
    $media->removeIfUnattached(1, (int) $record['id']);
    $suite->same(1, (int) $imagePdo->query('SELECT COUNT(*) FROM media WHERE id = ' . (int) $record['id'])->fetchColumn());
    $deleteMessage = $imagePdo->prepare('DELETE FROM scheduled_messages WHERE id = :id');
    $deleteMessage->execute([':id' => (int) $queued['id']]);
    $media->removeIfUnattached(1, (int) $record['id']);
    $suite->same(0, (int) $imagePdo->query('SELECT COUNT(*) FROM media WHERE id = ' . (int) $record['id'])->fetchColumn());
});

$suite->run('immediate MMS sends media without typed text, sends text separately, and renders its Inbox preview', function () use ($suite): void {
    $pdo = phase4Database();
    $ownerDirectory = Paths::path('storage', 'media', '1');
    $createdDirectory = !is_dir($ownerDirectory);
    if ($createdDirectory && !mkdir($ownerDirectory, 0700, true) && !is_dir($ownerDirectory)) {
        throw new RuntimeException('Private test media directory could not be created.');
    }
    $token = bin2hex(random_bytes(16));
    $compressedRelative = 'storage/media/1/' . $token . '-compressed.jpg';
    $thumbnailRelative = 'storage/media/1/' . $token . '-thumb.jpg';
    $compressedPath = Paths::path('storage', 'media', '1', $token . '-compressed.jpg');
    $thumbnailPath = Paths::path('storage', 'media', '1', $token . '-thumb.jpg');
    $jpegBytes = base64_decode('/9j/4AAQSkZJRgABAQEAYABgAAD//gA7Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2NjIpLCBxdWFsaXR5ID0gODAK/9sAQwAGBAUGBQQGBgUGBwcGCAoQCgoJCQoUDg8MEBcUGBgXFBYWGh0lHxobIxwWFiAsICMmJykqKRkfLTAtKDAlKCko/9sAQwEHBwcKCAoTCgoTKBoWGigoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgo/8AAEQgAAgACAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/aAAwDAQACEQMRAD8A4Oiiiv1E+PP/2Q==', true);
    if (!is_string($jpegBytes) || !is_array(@getimagesizefromstring($jpegBytes))) {
        throw new RuntimeException('The valid private preview fixture could not be decoded.');
    }
    $compressedBytes = $jpegBytes;
    $thumbnailBytes = $jpegBytes;
    $savedSession = $_SESSION;
    try {
        if (file_put_contents($compressedPath, $compressedBytes, LOCK_EX) !== strlen($compressedBytes)
            || file_put_contents($thumbnailPath, $thumbnailBytes, LOCK_EX) !== strlen($thumbnailBytes)) {
            throw new RuntimeException('Private test media files could not be written.');
        }
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $mediaInsert = $pdo->prepare(
            'INSERT INTO media (owner_user_id, original_name, mime_type, extension, original_path, compressed_path,
                thumbnail_path, original_size, compressed_size, width, height, sha256, created_at)
             VALUES (1, \'preview-test.jpg\', \'image/jpeg\', \'jpg\', :original_path, :compressed_path,
                :thumbnail_path, :original_size, :compressed_size, 320, 240, :sha256, :created_at)'
        );
        $mediaInsert->execute([
            ':original_path' => 'storage/media/1/' . $token . '-original.jpg',
            ':compressed_path' => $compressedRelative,
            ':thumbnail_path' => $thumbnailRelative,
            ':original_size' => strlen($compressedBytes),
            ':compressed_size' => strlen($compressedBytes),
            ':sha256' => hash('sha256', $compressedBytes),
            ':created_at' => $now,
        ]);
        $mediaId = (int) $pdo->lastInsertId();
        $sessionId = 'immediate-mms-preview-session';
        $sessionInsert = $pdo->prepare(
            'INSERT INTO sessions_cache (owner_user_id, ns_domain, session_id, remote, smsani, participants, created_at, updated_at)
             VALUES (1, \'example.invalid\', :session_id, \'15551234567\', \'15557654321\', \'15551234567\', :created, :updated)'
        );
        $sessionInsert->execute([':session_id' => $sessionId, ':created' => $now, ':updated' => $now]);

        $media = new MediaStorage($pdo);
        $outbound = new OutboundService($pdo, $media);
        $created = $outbound->createScheduledMessage(
            1,
            '15557654321',
            ['15551234567'],
            'Please look at this image',
            $mediaId,
            $sessionId,
            '',
            $outbound->preferences(1)
        );
        $suite->same(2, count($created['parts'] ?? []));
        $suite->same(['mms', 'sms'], array_column($created['parts'], 'message_type'));
        $suite->same((int) $created['id'], (int) ($created['parts'][1]['depends_on_id'] ?? 0));
        $suite->same((int) $created['id'], (int) $pdo->query('SELECT depends_on_id FROM scheduled_messages WHERE id = ' . (int) $created['parts'][1]['id'])->fetchColumn());
        $suite->same('', $pdo->query('SELECT body FROM scheduled_messages WHERE id = ' . (int) $created['id'])->fetchColumn());
        $imageOnly = $outbound->createScheduledMessage(
            1,
            '15557654321',
            ['15551234567'],
            '',
            $mediaId,
            $sessionId,
            '',
            $outbound->preferences(1)
        );
        $suite->same(1, count($imageOnly['parts'] ?? []));
        $suite->same('mms', $imageOnly['message_type'] ?? null);
        $suite->same(null, $imageOnly['parts'][0]['depends_on_id'] ?? null);
        $suite->same('', $pdo->query('SELECT body FROM scheduled_messages WHERE id = ' . (int) $imageOnly['id'])->fetchColumn());
        $pdo->prepare('DELETE FROM scheduled_messages WHERE id = :id')->execute([':id' => (int) $imageOnly['id']]);
        $futureLocal = (new DateTimeImmutable('now', new DateTimeZone((string) $outbound->preferences(1)['timezone'])))
            ->modify('+5 minutes')->format('Y-m-d\\TH:i');
        $cancelled = $outbound->createScheduledMessage(
            1, '15557654321', ['15551234567'], 'Cancel the whole image and text send', $mediaId,
            $sessionId, $futureLocal, $outbound->preferences(1)
        );
        $outbound->controlScheduledMessage(1, (int) $cancelled['id'], 'cancel');
        $suite->same('cancelled', $pdo->query('SELECT status FROM scheduled_messages WHERE id = ' . (int) $cancelled['id'])->fetchColumn());
        $suite->same('cancelled', $pdo->query('SELECT status FROM scheduled_messages WHERE id = ' . (int) $cancelled['parts'][1]['id'])->fetchColumn());

        $provider = new FakeMessagingProvider();
        $provider->sendOutcomes = [
            ['message-id' => 'immediate-preview-mms-id'],
            ['message-id' => 'immediate-preview-sms-id'],
        ];
        $worker = new OutboundWorker($pdo, $provider, $media);
        $sendAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+2 seconds');
        $blockedSms = $worker->sendScheduledMessageImmediately(1, (int) $created['parts'][1]['id'], $sendAt);
        $suite->same('queued', $blockedSms['status'] ?? null);
        $suite->same(0, count($provider->calls));
        $mmsOutcome = $worker->sendScheduledMessageImmediately(1, (int) $created['parts'][0]['id'], $sendAt);
        $smsOutcome = $worker->sendScheduledMessageImmediately(1, (int) $created['parts'][1]['id'], $sendAt);
        $suite->same('sent', $mmsOutcome['status'] ?? null);
        $suite->same('sent', $smsOutcome['status'] ?? null);
        $suite->same(2, count($provider->calls));
        $mmsPayload = $provider->calls[0]['payload'] ?? [];
        $smsPayload = $provider->calls[1]['payload'] ?? [];
        $suite->same('mms', $mmsPayload['type'] ?? null);
        $suite->true(!isset($mmsPayload['message']));
        $suite->true(isset($mmsPayload['data']) && !str_contains((string) $mmsPayload['data'], 'Please look at this image'));
        $suite->same('sms', $smsPayload['type'] ?? null);
        $suite->same('Please look at this image', $smsPayload['message'] ?? null);
        $suite->true(!isset($smsPayload['data']));

        $uncertain = $outbound->createScheduledMessage(
            1, '15557654321', ['15551234567'], 'Hold this text if MMS is uncertain', $mediaId,
            $sessionId, '', $outbound->preferences(1)
        );
        $provider->sendOutcomes = [new NetSapiensException('transport_error', null, true)];
        $uncertainNow = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+2 seconds');
        $uncertainMms = $worker->sendScheduledMessageImmediately(1, (int) $uncertain['parts'][0]['id'], $uncertainNow);
        $heldSms = $worker->sendScheduledMessageImmediately(1, (int) $uncertain['parts'][1]['id'], $uncertainNow);
        $suite->same('failed', $uncertainMms['status'] ?? null);
        $suite->same('delivery_uncertain', $uncertainMms['error_code'] ?? null);
        $suite->same('queued', $heldSms['status'] ?? null);
        $suite->same(3, count($provider->calls));
        $background = $worker->run(10, new DateTimeImmutable($uncertain['scheduled_at'], new DateTimeZone('UTC')));
        $suite->same(0, $background['scheduled']);
        $suite->same(3, count($provider->calls));

        $definiteFailure = $outbound->createScheduledMessage(
            1, '15557654321', ['15551234567'], 'Text after a definitive MMS rejection', $mediaId,
            $sessionId, '', $outbound->preferences(1)
        );
        $provider->sendOutcomes = [
            new NetSapiensException('provider_rejected', 400, false),
            ['message-id' => 'definite-failure-text-sms'],
        ];
        $failureNow = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+2 seconds');
        $failedMms = $worker->sendScheduledMessageImmediately(1, (int) $definiteFailure['parts'][0]['id'], $failureNow);
        $sentText = $worker->sendScheduledMessageImmediately(1, (int) $definiteFailure['parts'][1]['id'], $failureNow);
        $suite->same('failed', $failedMms['status'] ?? null);
        $suite->same('provider_rejected', $failedMms['error_code'] ?? null);
        $suite->same('sent', $sentText['status'] ?? null);
        $suite->same(5, count($provider->calls));
        $failedMmsPayload = $provider->calls[3]['payload'] ?? [];
        $sentTextPayload = $provider->calls[4]['payload'] ?? [];
        $suite->true(!isset($failedMmsPayload['message']));
        $suite->same('Text after a definitive MMS rejection', $sentTextPayload['message'] ?? null);
        $worker->run(10, new DateTimeImmutable($definiteFailure['scheduled_at'], new DateTimeZone('UTC')));
        $suite->same(5, count($provider->calls));

        $processor = new WebhookEventProcessor($pdo, new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        $event = [
            'id' => 'immediate-preview-mms-id',
            'messagesession-id' => $sessionId,
            'domain' => 'example.invalid',
            'user' => 'alice',
            'direction' => 'outbound',
            'type' => 'mms',
            'status' => 'sent',
            'text' => '',
            'from-number' => '15557654321',
            'terminating-number' => '15551234567',
            'messagesession-remote' => '15551234567',
            'messagesession-sms-number' => '15557654321',
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        $suite->true($processor->applyReconciledMessage(
            1,
            ['ns_domain' => 'example.invalid', 'ns_user' => 'alice'],
            $event,
            gmdate('Y-m-d\TH:i:s\Z')
        ));
        $thread = (new InboxService($pdo, $media))->thread(1, $sessionId, [
            'folder' => 'inbox', 'q' => '', 'status' => 'all', 'type' => 'all',
        ]);
        $suite->same($mediaId, (int) ($thread['messages'][0]['media_files'][0]['id'] ?? 0));
        $preview = $media->preview(1, $mediaId);
        $suite->same($thumbnailBytes, $preview['bytes'] ?? null);
        $previewInfo = is_string($preview['bytes'] ?? null) ? @getimagesizefromstring($preview['bytes']) : false;
        $suite->same('image/jpeg', is_array($previewInfo) ? ($previewInfo['mime'] ?? null) : null);
        $suite->same(null, $media->preview(2, $mediaId));

        $_SESSION['user_id'] = 1;
        $_SESSION['auth_version'] = 1;
        $_SESSION['last_activity'] = time();
        $auth = new Auth($pdo, new Csrf());
        $sync = new MessageSyncService($pdo, $provider, $processor);
        $inbox = new \SmsApp\Http\Controllers\InboxController(
            new InboxService($pdo, $media),
            $outbound,
            $sync,
            $auth,
            new \SmsApp\Http\View(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views'),
            'Test'
        );
        $rendered = $inbox->index(new Request('GET', '/app/inbox', ['session' => $sessionId], [], [], '127.0.0.1', 'Inbox image preview test'));
        $suite->true(str_contains($rendered->body, 'Preview of preview-test.jpg'));
        $suite->true(str_contains($rendered->body, '/app/media/' . $mediaId . '/preview'));
        preg_match('/<textarea id="inbox-reply-body"[^>]*>/', $rendered->body, $replyTextarea);
        $suite->true(isset($replyTextarea[0]) && !str_contains($replyTextarea[0], 'required'));
    } finally {
        $_SESSION = $savedSession;
        @unlink($compressedPath);
        @unlink($thumbnailPath);
        if ($createdDirectory) {
            $entries = @scandir($ownerDirectory);
            if (is_array($entries) && count($entries) <= 2) {
                @rmdir($ownerDirectory);
            }
        }
    }
});

$suite->run('outbound MMS media is linked to owner-scoped conversation records for schedules and campaigns', function () use ($suite): void {
    $pdo = phase4Database();
    $now = '2026-12-15T12:00:00Z';
    $mediaToken = bin2hex(random_bytes(16));
    $mediaDirectory = Paths::path('storage', 'media', '1');
    $createdMediaDirectory = !is_dir($mediaDirectory);
    if ($createdMediaDirectory && !mkdir($mediaDirectory, 0700, true) && !is_dir($mediaDirectory)) {
        throw new RuntimeException('Private test media directory could not be created.');
    }
    $originalRelative = 'storage/media/1/' . $mediaToken . '-original.jpg';
    $compressedRelative = 'storage/media/1/' . $mediaToken . '-compressed.jpg';
    $thumbnailRelative = 'storage/media/1/' . $mediaToken . '-thumb.jpg';
    $compressedPath = Paths::path('storage', 'media', '1', $mediaToken . '-compressed.jpg');
    $thumbnailPath = Paths::path('storage', 'media', '1', $mediaToken . '-thumb.jpg');
    $compressedBytes = 'compressed-image';
    $thumbnailBytes = 'thumbnail-image';
    if (file_put_contents($compressedPath, $compressedBytes, LOCK_EX) !== strlen($compressedBytes)
        || file_put_contents($thumbnailPath, $thumbnailBytes, LOCK_EX) !== strlen($thumbnailBytes)) {
        @unlink($compressedPath);
        @unlink($thumbnailPath);
        throw new RuntimeException('Private test media files could not be written.');
    }
    register_shutdown_function(static function () use ($compressedPath, $thumbnailPath, $mediaDirectory, $createdMediaDirectory): void {
        @unlink($compressedPath);
        @unlink($thumbnailPath);
        if ($createdMediaDirectory) {
            @rmdir($mediaDirectory);
        }
    });

    $mediaInsert = $pdo->prepare(
        'INSERT INTO media (owner_user_id, original_name, mime_type, extension, original_path, compressed_path,
            thumbnail_path, original_size, compressed_size, width, height, sha256, created_at)
         VALUES (1, \'private-update.jpg\', \'image/jpeg\', \'jpg\', :original_path, :compressed_path,
            :thumbnail_path, 128, :compressed_size, 320, 240, :hash, :created_at)'
    );
    $mediaInsert->execute([
        ':original_path' => $originalRelative,
        ':compressed_path' => $compressedRelative,
        ':thumbnail_path' => $thumbnailRelative,
        ':compressed_size' => strlen($compressedBytes),
        ':hash' => hash('sha256', $compressedBytes),
        ':created_at' => $now,
    ]);
    $mediaId = (int) $pdo->lastInsertId();

    $insertSession = $pdo->prepare(
        'INSERT INTO sessions_cache (owner_user_id, ns_domain, session_id, remote, smsani, created_at, updated_at)
         VALUES (1, \'example.invalid\', :session_id, :remote, \'15557654321\', :created_at, :updated_at)'
    );
    $insertMessage = $pdo->prepare(
        'INSERT INTO messages (owner_user_id, session_id, ns_message_id, direction, type, status, text,
            from_num, to_num, media_type, media_size, occurred_at, created_at, updated_at)
         VALUES (1, :session_id, :provider_id, \'outbound\', \'mms\', \'sent\', :body,
            \'15557654321\', :recipient, \'image/jpeg\', 64, :occurred_at, :created_at, :updated_at)'
    );
    $insertScheduled = $pdo->prepare(
        'INSERT INTO scheduled_messages (owner_user_id, sms_number, recipient_number, body, attachment_ids_json,
            scheduled_at, timezone, status, claimed_at, sent_at, message_type, recipients_json, session_id,
            created_at, updated_at)
         VALUES (1, \'15557654321\', :recipient, :body, :attachments, :scheduled_at, \'UTC\', :status,
            :claimed_at, :sent_at, \'mms\', :recipients, :session_id, :created_at, :updated_at)'
    );
    $scheduledSession = 'outbound-media-scheduled';
    $insertSession->execute([':session_id' => $scheduledSession, ':remote' => '15551234567', ':created_at' => $now, ':updated_at' => $now]);
    $scheduledBody = 'Your requested image update';
    $insertMessage->execute([
        ':session_id' => $scheduledSession,
        ':provider_id' => 'provider-scheduled-media',
        ':body' => $scheduledBody,
        ':recipient' => '15551234567',
        ':occurred_at' => $now,
        ':created_at' => $now,
        ':updated_at' => $now,
    ]);
    $scheduledMessageId = (int) $pdo->lastInsertId();
    $insertScheduled->execute([
        ':recipient' => '15551234567',
        ':body' => $scheduledBody,
        ':attachments' => json_encode([$mediaId], JSON_THROW_ON_ERROR),
        ':scheduled_at' => $now,
        ':status' => 'sent',
        ':claimed_at' => $now,
        ':sent_at' => $now,
        ':recipients' => json_encode(['15551234567'], JSON_THROW_ON_ERROR),
        ':session_id' => $scheduledSession,
        ':created_at' => $now,
        ':updated_at' => $now,
    ]);
    $scheduledId = (int) $pdo->lastInsertId();
    $pdo->prepare('UPDATE scheduled_messages SET provider_message_id = :provider_id WHERE id = :id')
        ->execute([':provider_id' => 'provider-scheduled-media', ':id' => $scheduledId]);
    $linker = new OutboundMediaLinker($pdo, new MediaStorage($pdo));
    $suite->same(1, $linker->linkFromWebhook(
        1, $scheduledMessageId, 'provider-scheduled-media', $scheduledSession,
        '15557654321', '15551234567', '', $now, $now, true
    ));
    $scheduledLink = $pdo->prepare('SELECT message_id, provider_message_id FROM scheduled_messages WHERE id = :id AND owner_user_id = 1');
    $scheduledLink->execute([':id' => $scheduledId]);
    $suite->same($scheduledMessageId, (int) ($scheduledLink->fetch()['message_id'] ?? 0));

    $pdo->exec("INSERT INTO users (username, email, password_hash, role, status, timezone, created_at, updated_at)
        VALUES ('second-outbound-owner', 'second-outbound-owner@example.invalid', 'hash', 'user', 'active', 'UTC', '{$now}', '{$now}')");
    $secondOwnerId = (int) $pdo->lastInsertId();
    $secondSession = 'outbound-media-second-owner';
    $otherSessionInsert = $pdo->prepare(
        'INSERT INTO sessions_cache (owner_user_id, ns_domain, session_id, remote, smsani, created_at, updated_at)
         VALUES (:owner, \'example.invalid\', :session_id, \'15551234567\', \'15557654321\', :created_at, :updated_at)'
    );
    $otherSessionInsert->execute([
        ':owner' => $secondOwnerId,
        ':session_id' => $secondSession,
        ':created_at' => $now,
        ':updated_at' => $now,
    ]);
    $otherMessageInsert = $pdo->prepare(
        'INSERT INTO messages (owner_user_id, session_id, ns_message_id, direction, type, status, text,
            from_num, to_num, occurred_at, created_at, updated_at)
         VALUES (:owner, :session_id, \'provider-second-owner-message\', \'outbound\', \'mms\', \'sent\', :body,
            \'15557654321\', \'15551234567\', :occurred_at, :created_at, :updated_at)'
    );
    $otherMessageInsert->execute([
        ':owner' => $secondOwnerId,
        ':session_id' => $secondSession,
        ':body' => $scheduledBody,
        ':occurred_at' => $now,
        ':created_at' => $now,
        ':updated_at' => $now,
    ]);
    $otherOwnerMessageId = (int) $pdo->lastInsertId();
    $suite->same(0, $linker->linkFromWebhook(
        1, $otherOwnerMessageId, 'provider-scheduled-media', $secondSession,
        '15557654321', '15551234567', $scheduledBody, $now, $now, true
    ));
    $scheduledLink->execute([':id' => $scheduledId]);
    $suite->same($scheduledMessageId, (int) ($scheduledLink->fetch()['message_id'] ?? 0));

    $campaignInsert = $pdo->prepare(
        'INSERT INTO campaigns (owner_user_id, name, sms_number, body, attachment_ids_json, status,
            consent_confirmed_at, scheduled_at, timezone, throttle_per_minute, created_at, updated_at)
         VALUES (1, \'Private campaign\', \'15557654321\', \'Campaign image update\', :attachments,
            \'completed\', :consented_at, :scheduled_at, \'UTC\', 30, :created_at, :updated_at)'
    );
    $campaignInsert->execute([
        ':attachments' => json_encode([$mediaId], JSON_THROW_ON_ERROR),
        ':consented_at' => $now,
        ':scheduled_at' => $now,
        ':created_at' => $now,
        ':updated_at' => $now,
    ]);
    $campaignId = (int) $pdo->lastInsertId();
    $campaignRecipientInsert = $pdo->prepare(
        'INSERT INTO campaign_recipients (campaign_id, recipient_number, status, attempts, claimed_at,
            sent_at, created_at, updated_at)
         VALUES (:campaign_id, \'15557654322\', \'sent\', 1, :claimed_at, :sent_at, :created_at, :updated_at)'
    );
    $campaignRecipientInsert->execute([
        ':campaign_id' => $campaignId,
        ':claimed_at' => $now,
        ':sent_at' => $now,
        ':created_at' => $now,
        ':updated_at' => $now,
    ]);
    $campaignRecipientId = (int) $pdo->lastInsertId();
    $campaignSession = 'outbound-media-campaign';
    $insertSession->execute([':session_id' => $campaignSession, ':remote' => '15557654322', ':created_at' => $now, ':updated_at' => $now]);
    $insertMessage->execute([
        ':session_id' => $campaignSession,
        ':provider_id' => 'provider-campaign-sms',
        ':body' => 'Campaign image update',
        ':recipient' => '15557654322',
        ':occurred_at' => $now,
        ':created_at' => $now,
        ':updated_at' => $now,
    ]);
    $campaignSmsMessageId = (int) $pdo->lastInsertId();
    $suite->same(0, $linker->linkFromWebhook(
        1, $campaignSmsMessageId, 'provider-campaign-sms', $campaignSession,
        '15557654321', '15557654322', 'Campaign image update', $now, $now
    ));
    $insertMessage->execute([
        ':session_id' => $campaignSession,
        ':provider_id' => 'provider-campaign-media',
        ':body' => 'Campaign image update',
        ':recipient' => '15557654322',
        ':occurred_at' => $now,
        ':created_at' => $now,
        ':updated_at' => $now,
    ]);
    $campaignMessageId = (int) $pdo->lastInsertId();
    $suite->same(1, $linker->linkFromWebhook(
        1, $campaignMessageId, 'provider-campaign-media', $campaignSession,
        '15557654321', '15557654322', 'private-update.jpg', $now, $now, true
    ));
    $campaignLink = $pdo->prepare('SELECT message_id FROM campaign_recipients WHERE id = :id AND campaign_id = :campaign_id');
    $campaignLink->execute([':id' => $campaignRecipientId, ':campaign_id' => $campaignId]);
    $suite->same($campaignMessageId, (int) ($campaignLink->fetchColumn() ?: 0));

    $webhookSession = 'outbound-media-webhook';
    $webhookBody = 'Image linked by the message event';
    $insertScheduled->execute([
        ':recipient' => '15551234567',
        ':body' => $webhookBody,
        ':attachments' => json_encode([$mediaId], JSON_THROW_ON_ERROR),
        ':scheduled_at' => $now,
        ':status' => 'claimed',
        ':claimed_at' => $now,
        ':sent_at' => null,
        ':recipients' => json_encode(['15551234567'], JSON_THROW_ON_ERROR),
        ':session_id' => null,
        ':created_at' => $now,
        ':updated_at' => $now,
    ]);
    $webhookScheduledId = (int) $pdo->lastInsertId();
    $crypto = new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    $processor = new WebhookEventProcessor($pdo, $crypto);
    $providerEvent = [
        'id' => 'provider-webhook-media',
        'messagesession-id' => $webhookSession,
        'domain' => 'example.invalid',
        'user' => 'alice',
        'direction' => 'outbound',
        'type' => 'mms',
        'status' => 'sent',
        'text' => '',
        'from-number' => '15557654321',
        'terminating-number' => '15551234567',
        'messagesession-remote' => '15551234567',
        'messagesession-sms-number' => '15557654321',
        'timestamp' => $now,
    ];
    $suite->true($processor->applyReconciledMessage(1, ['ns_domain' => 'example.invalid', 'ns_user' => 'alice'], $providerEvent, $now));
    $webhookMessage = $pdo->prepare('SELECT id FROM messages WHERE owner_user_id = 1 AND ns_message_id = :id');
    $webhookMessage->execute([':id' => 'provider-webhook-media']);
    $webhookMessageId = (int) $webhookMessage->fetchColumn();
    $webhookLink = $pdo->prepare('SELECT message_id, provider_message_id FROM scheduled_messages WHERE id = :id AND owner_user_id = 1');
    $webhookLink->execute([':id' => $webhookScheduledId]);
    $webhookLinkRow = $webhookLink->fetch();
    $suite->same($webhookMessageId, (int) ($webhookLinkRow['message_id'] ?? 0));
    $suite->same('provider-webhook-media', $webhookLinkRow['provider_message_id'] ?? null);

    $metadataEvent = array_replace($providerEvent, [
        'id' => 'provider-metadata-only',
        'text' => 'MMS metadata without a private file',
    ]);
    $suite->true($processor->applyReconciledMessage(
        1, ['ns_domain' => 'example.invalid', 'ns_user' => 'alice'], $metadataEvent, $now
    ));

    $thread = (new InboxService($pdo))->thread(1, $webhookSession, [
        'folder' => 'inbox', 'q' => '', 'status' => 'all', 'type' => 'all',
    ]);
    $suite->same($mediaId, (int) ($thread['messages'][0]['media_files'][0]['id'] ?? 0));
    $suite->same('private-update.jpg', $thread['messages'][0]['media_files'][0]['original_name'] ?? null);
    $suite->same('mms', strtolower((string) ($thread['messages'][1]['type'] ?? '')));
    $suite->same([], $thread['messages'][1]['media_files'] ?? null);
    $suite->same(0, (new MediaStorage($pdo))->linkToMessage(2, $webhookMessageId, [$mediaId]));
    $suite->same(3, (int) $pdo->query('SELECT COUNT(*) FROM message_media WHERE owner_user_id = 1 AND media_id = ' . $mediaId)->fetchColumn());
    @unlink($compressedPath);
    @unlink($thumbnailPath);
    $suite->same(false, (new MediaStorage($pdo))->isAvailablePrivateImage(1, $mediaId));
    $threadWithoutPrivateImage = (new InboxService($pdo))->thread(1, $webhookSession, [
        'folder' => 'inbox', 'q' => '', 'status' => 'all', 'type' => 'all',
    ]);
    $suite->same([], $threadWithoutPrivateImage['messages'][0]['media_files'] ?? null);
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

$suite->run('NetSapiens v44.4 contact methods use documented routes and payloads', function () use ($suite): void {
    $tempFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'smsapp-test-' . bin2hex(random_bytes(6)) . '.enc';
    $repository = new SettingsRepository($tempFile, new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $settings = SettingsRepository::defaults();
    $settings['netsapiens']['base_url'] = 'https://pbx.example.invalid';
    $settings['netsapiens']['api_key'] = 'test-api-key';
    $repository->save($settings);
    $contact = [
        'unique-id' => 'person-1', 'name-first-name' => 'Pat', 'name-middle-name' => '', 'name-last-name' => 'Lee',
        'email' => 'pat@example.invalid', 'company' => 'Example Co', 'phonenumber-work' => '15551234567',
        'phonenumber-cell' => '', 'phonenumber-fax' => '', 'phonenumber-home' => '', 'tags' => 'provider-tag',
        'created-datetime' => '2024-01-02T03:04:05Z',
    ];
    $transport = new FakeHttpTransport(static function (string $method, string $url, array $headers, ?string $body) use ($contact): HttpResponse {
        $path = (string) parse_url($url, PHP_URL_PATH);
        if ($method === 'GET' && str_ends_with($path, '/domains/example.invalid/users/alice/contacts')) {
            return new HttpResponse(200, [], '[]');
        }
        if ($method === 'GET' && str_ends_with($path, '/domains/example.invalid/contacts')) {
            return new HttpResponse(200, [], '[]');
        }
        if ($method === 'GET' && str_ends_with($path, '/contacts/person-1')) {
            return new HttpResponse(200, [], json_encode($contact, JSON_THROW_ON_ERROR));
        }
        if ($method === 'GET' && str_ends_with($path, '/contacts/shared-1')) {
            return new HttpResponse(200, [], json_encode(array_replace($contact, ['unique-id' => 'shared-1']), JSON_THROW_ON_ERROR));
        }
        if (in_array($method, ['POST', 'PUT', 'DELETE'], true)) {
            return new HttpResponse($method === 'DELETE' || $method === 'PUT' ? 202 : 200, [], '{"code":202,"message":"Accepted"}');
        }
        return new HttpResponse(404, [], '{}');
    });
    $client = new NetSapiensClient($repository, $transport, new MemoryTokenCache(), new NoopRateLimiter(), new Logger(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'smsapp-test.log'));
    $payload = [
        'name-first-name' => 'Pat', 'name-middle-name' => '', 'name-last-name' => 'Lee', 'email' => 'pat@example.invalid',
        'company' => 'Example Co', 'phonenumber-work' => '15551234567', 'phonenumber-cell' => '',
        'phonenumber-fax' => '', 'phonenumber-home' => '',
    ];
    $suite->same([], $client->listPersonalContacts('example.invalid', 'alice'));
    $suite->same([], $client->listSharedContacts('example.invalid'));
    $suite->same('person-1', $client->getPersonalContact('example.invalid', 'alice', 'person-1')['unique-id'] ?? null);
    $suite->same('shared-1', $client->getSharedContact('example.invalid', 'shared-1')['unique-id'] ?? null);
    $suite->same(202, $client->createPersonalContact('example.invalid', 'alice', $payload)['code'] ?? null);
    $suite->same(202, $client->updatePersonalContact('example.invalid', 'alice', 'person-1', $payload + ['created-datetime' => '2024-01-02T03:04:05Z'])['code'] ?? null);
    $client->deletePersonalContact('example.invalid', 'alice', 'person-1');
    $suite->same(202, $client->createSharedContact('example.invalid', $payload)['code'] ?? null);
    $suite->same(202, $client->updateSharedContact('example.invalid', 'shared-1', $payload)['code'] ?? null);
    $client->deleteSharedContact('example.invalid', 'shared-1');
    $suite->true(str_ends_with($transport->requests[0]['url'], '/domains/example.invalid/users/alice/contacts'));
    $suite->true(str_ends_with($transport->requests[1]['url'], '/domains/example.invalid/contacts'));
    $suite->same('POST', $transport->requests[4]['method']);
    $suite->true(str_ends_with($transport->requests[4]['url'], '/domains/example.invalid/users/alice/contacts'));
    $suite->same($payload, json_decode((string) $transport->requests[4]['body'], true));
    $updatePayload = json_decode((string) $transport->requests[5]['body'], true);
    $suite->same('2024-01-02T03:04:05Z', $updatePayload['created-datetime'] ?? null);
    $suite->true(!array_key_exists('tags', $updatePayload));
    $suite->true(str_ends_with($transport->requests[6]['url'], '/domains/example.invalid/users/alice/contacts/person-1'));
    $suite->same('POST', $transport->requests[7]['method']);
    $suite->true(str_ends_with($transport->requests[7]['url'], '/domains/example.invalid/contacts'));
    $suite->same($payload, json_decode((string) $transport->requests[7]['body'], true));
    $suite->true(str_ends_with($transport->requests[9]['url'], '/domains/example.invalid/contacts/shared-1'));

    $failedPostTransport = new FakeHttpTransport(static fn (): HttpResponse => new HttpResponse(503, [], '{"error":"temporary"}'));
    $failedPostClient = new NetSapiensClient($repository, $failedPostTransport, new MemoryTokenCache(), new NoopRateLimiter(), new Logger(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'smsapp-test.log'));
    $suite->throws(static fn () => $failedPostClient->createPersonalContact('example.invalid', 'alice', $payload));
    $suite->same(1, count($failedPostTransport->requests));
    @unlink($tempFile);
});

$suite->run('Phase 6 personal and shared contact CRUD preserves app-only metadata', function () use ($suite): void {
    $pdo = phase6Database();
    $alice = insertPhase6User($pdo, 'contacts-crud', 'example.invalid', 'alice');
    $provider = new FakeMessagingProvider();
    $provider->omitCreatedContactId = true;
    $service = new ContactsService($pdo, $provider);
    $personal = $service->createContact($alice, phase6ContactInput([
        'first_name' => 'Pat', 'last_name' => 'Lee', 'email' => 'pat@example.invalid', 'notes' => 'local-only note',
    ]), 'personal');
    $suite->same('personal', $personal['scope']);
    $suite->same($alice, $personal['owner_user_id']);
    $suite->same('personal-1', $personal['ns_contact_id']);
    $suite->same('local-only note', $personal['data']['notes']);
    $suite->true(preg_match('/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}Z$/D', (string) ($personal['data']['created_datetime'] ?? '')) === 1);
    $personalId = (int) $personal['id'];
    $suite->throws(static fn () => $service->createContact($alice, phase6ContactInput(['tags' => 'cannot-write']), 'personal'));
    $updatedPersonal = $service->updateContact($alice, $personalId, [
        'first_name' => 'Patricia', 'middle_name' => '', 'last_name' => 'Lee', 'email' => 'pat@example.invalid',
        'company' => 'Example Co', 'work_phone' => '15551234567', 'cell_phone' => '', 'fax_phone' => '',
        'home_phone' => '', 'notes' => 'edited note',
    ]);
    $suite->same('Patricia Lee', $updatedPersonal['full_name']);
    $suite->same('edited note', $updatedPersonal['data']['notes']);
    $personalUpdate = array_values(array_filter($provider->calls, static fn (array $call): bool => $call['operation'] === 'updatePersonalContact'))[0] ?? [];
    $suite->same('created-datetime', array_key_last($personalUpdate['payload'] ?? []));
    $suite->true(!array_key_exists('notes', $personalUpdate['payload'] ?? []));
    $suite->throws(static fn () => $service->updateContact($alice, $personalId, [
        'first_name' => 'Patricia', 'middle_name' => '', 'last_name' => 'Lee', 'email' => 'pat@example.invalid',
        'company' => 'Example Co', 'work_phone' => '15551234567', 'cell_phone' => '', 'fax_phone' => '',
        'home_phone' => '', 'tags' => 'attempted-provider-tag-change',
    ]));

    $shared = $service->createContact($alice, phase6ContactInput([
        'first_name' => 'Domain', 'last_name' => 'Contact', 'email' => 'domain@example.invalid', 'notes' => 'shared app note',
    ]), 'shared');
    $suite->same('shared', $shared['scope']);
    $suite->same(null, $shared['owner_user_id']);
    $suite->same('shared-1', $shared['ns_contact_id']);
    $suite->same('', $shared['data']['tags']);
    $suite->same('shared app note', $shared['data']['notes']);
    $listCalls = array_values(array_filter($provider->calls, static fn (array $call): bool => $call['operation'] === 'listPersonalContacts'));
    $suite->same('example.invalid/alice', $listCalls[array_key_last($listCalls)]['id'] ?? null);
    $suite->same([], array_values(array_filter($provider->calls, static fn (array $call): bool => $call['operation'] === 'listSharedContacts')));
    $sharedId = (int) $shared['id'];
    $updatedShared = $service->updateContact($alice, $sharedId, [
        'first_name' => 'Domain', 'middle_name' => '', 'last_name' => 'Contact', 'email' => 'domain@example.invalid',
        'company' => 'Updated Co', 'work_phone' => '15551234567', 'cell_phone' => '', 'fax_phone' => '', 'home_phone' => '',
    ]);
    $suite->same('Updated Co', $updatedShared['data']['company']);
    $suite->same('shared app note', $updatedShared['data']['notes']);
    $suite->same('shared', $service->deleteContact($alice, $sharedId));
    $suite->same('personal', $service->deleteContact($alice, $personalId));
    $suite->same([], $service->contacts($alice));

    $companyOnly = $service->createContact($alice, phase6ContactInput([
        'first_name' => '', 'last_name' => '', 'email' => '', 'company' => 'Standalone Company', 'work_phone' => '',
    ]), 'app_shared');
    $suite->same('Standalone Company', $companyOnly['full_name']);
});

$suite->run('Phase 6 contact sync is atomic, tenant-scoped, and keeps app metadata', function () use ($suite): void {
    $pdo = phase6Database();
    $alice = insertPhase6User($pdo, 'contacts-sync', 'example.invalid', 'alice');
    $provider = new FakeMessagingProvider();
    $provider->personalContacts = [[
        'unique-id' => 'personal-1', 'name-first-name' => 'Pat', 'name-middle-name' => '', 'name-last-name' => 'Lee',
        'email' => 'pat@example.invalid', 'company' => 'Example Co', 'phonenumber-work' => '15551234567',
        'phonenumber-cell' => '', 'phonenumber-fax' => '', 'phonenumber-home' => '', 'tags' => 'provider-tag',
        'created-datetime' => '2024-01-02T03:04:05Z',
    ], [
        'unique-id' => 'shared-1', 'shared' => true,
        'name-first-name' => 'Domain', 'name-middle-name' => '', 'name-last-name' => 'Shared',
        'email' => 'shared@example.invalid', 'company' => '', 'phonenumber-work' => '', 'phonenumber-cell' => '',
        'phonenumber-fax' => '', 'phonenumber-home' => '', 'tags' => 'shared_domain,,post,',
        'created-datetime' => '2024-02-03T00:00:00Z',
    ]];
    $provider->sharedContacts = [[
        'unique-id' => 'shared-1', 'name-first-name' => 'Domain', 'name-middle-name' => '', 'name-last-name' => 'Shared',
        'email' => 'shared@example.invalid', 'company' => '', 'phonenumber-work' => '', 'phonenumber-cell' => '',
        'phonenumber-fax' => '', 'phonenumber-home' => '', 'tags' => '', 'created-datetime' => '2024-02-03T00:00:00Z',
    ]];
    $service = new ContactsService($pdo, $provider);
    $appOnly = $service->createContact($alice, phase6ContactInput([
        'first_name' => 'Literal', 'last_name' => '100%_Ready', 'email' => 'literal@example.invalid',
        'notes' => 'keep app data', 'tags' => 'app-tag',
    ]), 'app_shared');
    $legacy = $pdo->prepare("INSERT INTO contacts_cache (
            owner_user_id, ns_contact_id, scope, ns_domain, full_name, phone_numbers, email_addresses, company, notes, tags,
            local_opt_status, created_at, updated_at
        ) VALUES (:owner, '', 'app_shared', 'example.invalid', 'Legacy Contact', :phones, :emails, 'Legacy Co', 'legacy note', 'legacy-tag', 'unknown', '2026-12-15T00:00:00Z', '2026-12-15T00:00:00Z')");
    $legacy->execute([
        ':owner' => $alice,
        ':phones' => json_encode(['work' => '15550000001'], JSON_THROW_ON_ERROR),
        ':emails' => json_encode(['legacy@example.invalid'], JSON_THROW_ON_ERROR),
    ]);
    $legacyId = (int) $pdo->lastInsertId();

    $result = $service->sync($alice);
    $suite->same(['personal' => 1, 'shared' => 1, 'removed' => 0], $result);
    $contacts = $service->contacts($alice);
    $personal = array_values(array_filter($contacts, static fn (array $contact): bool => $contact['scope'] === 'personal'))[0] ?? [];
    $shared = array_values(array_filter($contacts, static fn (array $contact): bool => $contact['scope'] === 'shared'))[0] ?? [];
    $suite->same('provider-tag', $personal['data']['tags'] ?? null);
    $suite->same('2024-01-02T03:04:05Z', $personal['data']['created_datetime'] ?? null);
    $legacyContact = array_values(array_filter($contacts, static fn (array $contact): bool => (int) $contact['id'] === $legacyId))[0] ?? [];
    $suite->same('Legacy', $legacyContact['data']['first_name'] ?? null);
    $suite->same('Contact', $legacyContact['data']['last_name'] ?? null);
    $suite->same('15550000001', $legacyContact['data']['work_phone'] ?? null);
    $suite->same('shared-1', $shared['ns_contact_id'] ?? null);
    $suite->same('post', $shared['data']['tags'] ?? null);
    $suite->same(1, count($service->contacts($alice, '%')));
    $suite->same(1, count($service->contacts($alice, '_')));
    $personalId = (int) $personal['id'];
    $service->updateContact($alice, $personalId, [
        'first_name' => 'Pat', 'middle_name' => '', 'last_name' => 'Lee', 'email' => 'pat@example.invalid',
        'company' => 'Example Co', 'work_phone' => '15551234567', 'cell_phone' => '', 'fax_phone' => '',
        'home_phone' => '', 'notes' => 'personal app note',
    ]);
    $service->sync($alice);
    $syncedPersonal = array_values(array_filter($service->contacts($alice), static fn (array $contact): bool => (int) $contact['id'] === $personalId))[0] ?? [];
    $suite->same('personal app note', $syncedPersonal['data']['notes'] ?? null);
    $suite->same('provider-tag', $syncedPersonal['data']['tags'] ?? null);
    $sharedWithNote = $service->createContact($alice, phase6ContactInput([
        'first_name' => 'Shared', 'last_name' => 'With Note', 'email' => 'shared-note@example.invalid', 'notes' => 'domain-visible app note',
    ]), 'shared');
    $sharedWithNoteId = (int) $sharedWithNote['id'];
    $service->sync($alice);
    $sharedWithNoteAfterSync = array_values(array_filter($service->contacts($alice), static fn (array $contact): bool => (int) $contact['id'] === $sharedWithNoteId))[0] ?? [];
    $suite->same('domain-visible app note', $sharedWithNoteAfterSync['data']['notes'] ?? null);
    $appOnlyId = (int) $appOnly['id'];
    $beforeFailure = $service->contacts($alice);
    /** @var list<array<string, mixed>> $malformedResponse */
    $malformedResponse = ['not-a-contact-object'];
    $provider->personalContacts = $malformedResponse;
    $suite->throws(static fn () => $service->sync($alice));
    $suite->same($beforeFailure, $service->contacts($alice));
    $provider->personalContacts = [];
    $provider->personalContactListFailure = new NetSapiensException('provider_error', 503);
    $suite->throws(static fn () => $service->sync($alice));
    $suite->same($beforeFailure, $service->contacts($alice));
    $provider->personalContactListFailure = null;
    $provider->sharedContacts = [];
    $result = $service->sync($alice);
    $suite->same(3, $result['removed']);
    $remaining = $service->contacts($alice);
    $suite->same(2, count($remaining));
    $appOnlyContact = array_values(array_filter($remaining, static fn (array $contact): bool => (int) $contact['id'] === $appOnlyId))[0] ?? [];
    $legacyAfterSync = array_values(array_filter($remaining, static fn (array $contact): bool => (int) $contact['id'] === $legacyId))[0] ?? [];
    $suite->same('keep app data', $appOnlyContact['data']['notes'] ?? null);
    $suite->same('app-tag', $appOnlyContact['data']['tags'] ?? null);
    $suite->same('Legacy', $legacyAfterSync['data']['first_name'] ?? null);
});

$suite->run('app-level read/edit sharing, private groups, and tenant boundaries are enforced', function () use ($suite): void {
    $pdo = phase6Database();
    $alice = insertPhase6User($pdo, 'contacts-owner', 'example.invalid', 'alice');
    $bob = insertPhase6User($pdo, 'contacts-recipient', 'example.invalid', 'bob');
    $eve = insertPhase6User($pdo, 'contacts-foreign', 'other.invalid', 'eve');
    $disabled = insertPhase6User($pdo, 'contacts-disabled', 'example.invalid', 'disabled', 'disabled');
    $provider = new FakeMessagingProvider();
    $service = new ContactsService($pdo, $provider);
    $unlinkedOwner = insertPhase6User($pdo, 'contacts-unlinked');
    $providerCallsBeforeLocalCreate = count($provider->calls);
    $unlinkedContact = $service->createContact($unlinkedOwner, phase6ContactInput([
        'first_name' => '', 'middle_name' => '', 'last_name' => '', 'email' => '', 'company' => 'Formerly unlinked company',
        'work_phone' => '', 'cell_phone' => '', 'fax_phone' => '', 'home_phone' => '',
    ]), 'app_shared');
    $unlinkedContactId = (int) $unlinkedContact['id'];
    $suite->same('', $unlinkedContact['ns_domain']);
    $suite->same($providerCallsBeforeLocalCreate, count($provider->calls));
    $linkUnlinkedOwner = $pdo->prepare("INSERT INTO user_ns_links (user_id, ns_user, ns_domain, timezone, created_at, updated_at) VALUES (:user_id, 'unlinked-owner', 'example.invalid', 'UTC', '2026-12-15T00:00:00Z', '2026-12-15T00:00:00Z')");
    $linkUnlinkedOwner->execute([':user_id' => $unlinkedOwner]);
    $service->setShare($unlinkedOwner, $unlinkedContactId, $bob, 'read');
    $sharedFormerlyUnlinked = array_values(array_filter($service->contacts($bob), static fn (array $contact): bool => (int) $contact['id'] === $unlinkedContactId))[0] ?? [];
    $suite->same('Formerly unlinked company', $sharedFormerlyUnlinked['full_name'] ?? null);
    $suite->same('read', $sharedFormerlyUnlinked['permission'] ?? null);
    $service->setShare($unlinkedOwner, $unlinkedContactId, $bob, 'none');
    $readOnly = $service->createContact($alice, phase6ContactInput([
        'first_name' => 'Read', 'last_name' => 'Only', 'email' => 'read@example.invalid', 'notes' => 'read note',
    ]), 'app_shared');
    $readOnlyId = (int) $readOnly['id'];
    $suite->throws(static fn () => $service->setShare($alice, $readOnlyId, $disabled, 'read'));
    $service->setShare($alice, $readOnlyId, $bob, 'read');
    $bobContact = array_values(array_filter($service->contacts($bob), static fn (array $contact): bool => (int) $contact['id'] === $readOnlyId))[0] ?? [];
    $suite->same('read', $bobContact['permission'] ?? null);
    $suite->same(false, $bobContact['is_owner'] ?? true);
    $suite->throws(static fn () => $service->updateContact($bob, $readOnlyId, ['first_name' => 'No', 'last_name' => 'Edit']));
    $suite->throws(static fn () => $service->deleteContact($bob, $readOnlyId));
    $bobGroup = $service->createGroup($bob, 'Favorites');
    $service->setGroupMember($bob, $bobGroup, $readOnlyId, true);
    $suite->same(1, $service->groups($bob)[0]['member_count'] ?? null);
    $service->setShare($alice, $readOnlyId, $bob, 'edit');
    $updated = $service->updateContact($bob, $readOnlyId, [
        'first_name' => 'Read', 'middle_name' => '', 'last_name' => 'Edited', 'email' => 'read@example.invalid',
        'company' => 'Example Co', 'work_phone' => '', 'cell_phone' => '', 'fax_phone' => '', 'home_phone' => '',
    ]);
    $suite->same('Read Edited', $updated['full_name']);
    $suite->same('read note', $updated['data']['notes']);
    $suite->throws(static fn () => $service->deleteContact($bob, $readOnlyId));
    $crossTenantDenied = false;
    try {
        $service->setShare($alice, $readOnlyId, $eve, 'edit');
    } catch (HttpException $exception) {
        $crossTenantDenied = $exception->publicCode === 'contact_share_tenant_mismatch';
    }
    $suite->true($crossTenantDenied);
    $foreignGroup = $service->createGroup($eve, 'Foreign');
    $suite->throws(static function () use ($pdo, $foreignGroup, $readOnlyId, $alice, $eve): void {
        $statement = $pdo->prepare('INSERT INTO contact_shares (contact_id, shared_with_user_id, permission, created_by, created_at) VALUES (:contact, :recipient, \'read\', :created_by, \'2026-12-15T00:00:00Z\')');
        $statement->execute([':contact' => $readOnlyId, ':recipient' => $eve, ':created_by' => $alice]);
    });
    $suite->throws(static function () use ($pdo, $foreignGroup, $readOnlyId): void {
        $statement = $pdo->prepare('INSERT INTO contact_group_members (group_id, contact_id, created_at) VALUES (:group_id, :contact_id, \'2026-12-15T00:00:00Z\')');
        $statement->execute([':group_id' => $foreignGroup, ':contact_id' => $readOnlyId]);
    });
    $service->setShare($alice, $readOnlyId, $bob, 'none');
    $suite->same([], $service->contacts($bob));
    $suite->same(0, $service->groups($bob)[0]['member_count'] ?? null);

    $keep = $service->createContact($alice, phase6ContactInput([
        'first_name' => 'Casey', 'middle_name' => '', 'last_name' => 'Jones', 'email' => 'casey@example.invalid',
        'company' => '', 'work_phone' => '', 'notes' => 'Primary', 'tags' => 'alpha',
    ]), 'app_shared');
    $duplicate = $service->createContact($alice, phase6ContactInput([
        'first_name' => '', 'middle_name' => 'M', 'last_name' => '', 'email' => 'casey@example.invalid',
        'company' => 'Acme', 'work_phone' => '15559876543', 'notes' => 'Details', 'tags' => 'beta; alpha',
    ]), 'app_shared');
    $keepId = (int) $keep['id'];
    $duplicateId = (int) $duplicate['id'];
    $suite->same(1, count($service->duplicates($alice)));
    $ownerGroup = $service->createGroup($alice, 'Work');
    $service->setGroupMember($alice, $ownerGroup, $keepId, true);
    $service->setGroupMember($alice, $ownerGroup, $duplicateId, true);
    $service->setShare($alice, $duplicateId, $bob, 'edit');
    $service->setGroupMember($bob, $bobGroup, $duplicateId, true);
    $merged = $service->mergeContacts($alice, $keepId, $duplicateId);
    $suite->same('Casey M Jones', $merged['full_name']);
    $suite->same('Acme', $merged['data']['company']);
    $suite->same('15559876543', $merged['data']['work_phone']);
    $suite->same("Primary\n\nDetails", $merged['data']['notes']);
    $suite->same('alpha, beta', $merged['data']['tags']);
    $suite->same([], array_values(array_filter($service->contacts($alice), static fn (array $contact): bool => (int) $contact['id'] === $duplicateId)));
    $bobMerged = array_values(array_filter($service->contacts($bob), static fn (array $contact): bool => (int) $contact['id'] === $keepId))[0] ?? [];
    $suite->same('edit', $bobMerged['permission'] ?? null);
    $suite->same(['Favorites'], $bobMerged['group_names'] ?? []);

    $pdo->prepare('DELETE FROM user_ns_links WHERE user_id = :user_id')->execute([':user_id' => $alice]);
    $link = $pdo->prepare("INSERT INTO user_ns_links (user_id, ns_user, ns_domain, timezone, created_at, updated_at) VALUES (:user_id, 'alice-new', 'new.invalid', 'UTC', '2026-12-15T00:00:00Z', '2026-12-15T00:00:00Z')");
    $link->execute([':user_id' => $alice]);
    $suite->true(!in_array($keepId, array_column($service->contacts($bob), 'id'), true));
    $suite->true(in_array($keepId, array_column($service->contacts($alice), 'id'), true));
    $suite->same(0, $service->groups($bob)[0]['member_count'] ?? null);
    $service->setShare($alice, $keepId, $bob, 'none');
    $suite->same([], $service->sharesForContact($alice, $keepId));
});

$suite->run('contact CSV import/export validates provider tags and prevents spreadsheet formulas', function () use ($suite): void {
    $pdo = phase6Database();
    $alice = insertPhase6User($pdo, 'contacts-csv', 'example.invalid', 'alice');
    $service = new ContactsService($pdo, new FakeMessagingProvider());
    $path = tempnam(sys_get_temp_dir(), 'smsapp-contacts-');
    if (!is_string($path)) {
        throw new RuntimeException('Could not create a temporary CSV file.');
    }
    $handle = fopen($path, 'wb');
    if (!is_resource($handle)) {
        throw new RuntimeException('Could not write a temporary CSV file.');
    }
    fputcsv($handle, ['first_name', 'last_name', 'email', 'company', 'work_phone', 'notes', 'tags'], ',', '"', '\\');
    fputcsv($handle, ['=HYPERLINK("https://example.invalid")', 'Imported', '', '=SUM(1,1)', '15551234568', 'formula note', 'safe-tag'], ',', '"', '\\');
    fclose($handle);
    $result = $service->importCsv($alice, $path, 'app_shared');
    $suite->same(1, $result['imported']);
    $suite->same(0, $result['failed']);
    $export = $service->exportCsv($alice);
    $suite->true(str_contains($export['content'], "'=HYPERLINK"));
    $suite->true(str_contains($export['content'], "'=SUM"));

    file_put_contents($path, "first_name,last_name,tags\nProvider,Contact,tag-not-writable\n");
    $providerImport = $service->importCsv($alice, $path, 'personal');
    $suite->same(0, $providerImport['imported']);
    $suite->same(1, $providerImport['failed']);
    $suite->same('provider_tags_not_writable', $providerImport['errors'][0]['code'] ?? null);
    @unlink($path);
});

$suite->run('contacts workspace separates directory, groups, and CSV tools and formats compact contact rows', function () use ($suite): void {
    $pdo = phase6Database();
    $ownerId = insertPhase6User($pdo, 'contacts-workspace-ui', 'example.invalid', 'alice');
    $provider = new FakeMessagingProvider();
    $service = new ContactsService($pdo, $provider);
    $service->createContact($ownerId, phase6ContactInput([
        'first_name' => 'Peter', 'last_name' => 'Thompson', 'email' => 'peter@example.invalid',
        'company' => 'Example Co', 'cell_phone' => '2123527376', 'work_phone' => '6465885860',
        'tags' => ',post,',
    ]), 'app_shared');
    $groupId = $service->createGroup($ownerId, 'Field team');
    $contactId = (int) ($service->contacts($ownerId)[0]['id'] ?? 0);
    $service->setGroupMember($ownerId, $groupId, $contactId, true);

    $savedSession = $_SESSION;
    $_SESSION['user_id'] = $ownerId;
    $_SESSION['auth_version'] = 1;
    $_SESSION['last_activity'] = time();
    try {
        $controller = new ContactsController(
            $pdo,
            $service,
            new Auth($pdo, new Csrf()),
            new View(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views'),
            new Logger(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'smsapp-contacts-ui-test.log'),
            'Test'
        );
        $render = static fn (array $query): string => $controller->index(new Request(
            'GET',
            '/app/contacts',
            $query,
            [],
            [],
            '127.0.0.1',
            'Contacts workspace UI test'
        ))->body;

        $directory = $render(['view' => 'directory']);
        $suite->true(str_contains($directory, 'Contacts workspace · People'));
        $suite->true(str_contains($directory, 'class="contacts-summary"'));
        $suite->true(str_contains($directory, 'Back to Inbox</a>'));
        $suite->true(str_contains($directory, '<table class="contacts-table">'));
        $suite->true(str_contains($directory, 'Peter Thompson'));
        $suite->true(str_contains($directory, '+1 (212) 352-7376'));
        $suite->true(str_contains($directory, '+1 (646) 588-5860'));
        $suite->true(str_contains($directory, 'class="contact-tag">post</span>'));
        $suite->true(!str_contains($directory, 'class="contact-tag"></span>'));
        $suite->true(str_contains($directory, 'view=compose&amp;to=2123527376'));
        $suite->true(str_contains($directory, 'data-contact-add-template'));
        $suite->true(str_contains($directory, 'Show more fields'));
        $suite->true(str_contains($directory, 'aria-current="page">Directory</a>'));
        $suite->same(1, substr_count($directory, 'data-contact-open-add'));
        $suite->true(!str_contains($directory, 'Download CSV template'));
        $suite->true(str_contains($directory, 'Group membership'));

        $groups = $render(['view' => 'groups']);
        $suite->true(str_contains($groups, 'contacts-groups-view'));
        $suite->true(str_contains($groups, 'Field team'));
        $suite->true(str_contains($groups, 'Create a group'));
        $suite->true(!str_contains($groups, '<table class="contacts-table">'));
        $suite->true(str_contains($groups, 'aria-current="page">Groups</a>'));

        $imports = $render(['view' => 'import']);
        $suite->true(str_contains($imports, 'data-contact-csv-dropzone'));
        $suite->true(str_contains($imports, 'Download CSV template'));
        $suite->true(str_contains($imports, 'Download contacts CSV'));
        $suite->true(is_file(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'contacts-template.csv'));
        $suite->true(!str_contains($imports, '<table class="contacts-table">'));
        $suite->true(str_contains($imports, 'aria-current="page">Import / export</a>'));

        $openAdd = $render(['view' => 'directory', 'add' => '1']);
        $suite->true(str_contains($openAdd, 'data-auto-open="add"'));
        $openEdit = $render(['view' => 'directory', 'edit' => (string) $contactId]);
        $suite->true(str_contains($openEdit, 'data-auto-edit="' . $contactId . '"'));
        $invalidEdit = $render(['view' => 'groups', 'edit' => (string) $contactId]);
        $suite->true(str_contains($invalidEdit, 'data-auto-edit=""'));

        $provider->personalContacts = [[
            'unique-id' => 'shared-ui-contact-1',
            'name-first-name' => 'Domain', 'name-middle-name' => '', 'name-last-name' => 'Contact',
            'email' => '', 'company' => '', 'phonenumber-work' => '', 'phonenumber-cell' => '15551234567',
            'phonenumber-fax' => '', 'phonenumber-home' => '', 'tags' => 'shared_domain,,post,',
            'created-datetime' => '2024-01-02T03:04:05Z',
        ]];
        $service->sync($ownerId);
        $sharedDirectory = $render(['view' => 'directory']);
        $suite->true(str_contains($sharedDirectory, 'NetSapiens · shared'));
        $suite->true(str_contains($sharedDirectory, 'class="contact-tag">post</span>'));
        $suite->true(!str_contains($sharedDirectory, 'class="contact-tag">shared_domain</span>'));

        $beforeSyncFailure = $service->contacts($ownerId);
        $provider->personalContactListFailure = new NetSapiensException('provider_error', 403);
        $syncResponse = $controller->sync(new Request('POST', '/app/contacts/sync', [], [], [], '127.0.0.1', 'Contacts workspace UI test'));
        $syncFailure = Flash::take();
        $suite->same(303, $syncResponse->status);
        $suite->true(str_contains((string) ($syncFailure['message'] ?? ''), 'HTTP 403'));
        $suite->true(str_contains((string) ($syncFailure['message'] ?? ''), 'linked user’s contacts request'));
        $suite->same($beforeSyncFailure, $service->contacts($ownerId));

        $provider->personalContactListFailure = null;
        $provider->sharedContacts = [];
        $provider->personalContacts = [[
            'unique-id' => 'sample-contact-id-1',
            'name-last-name' => 'Contact',
            'name-first-name' => 'Example',
            'name-middle-name' => '',
            'company' => '',
            'email' => '',
            'phonenumber-work' => '',
            'phonenumber-cell' => '15551234567',
            'phonenumber-home' => '',
            'phonenumber-fax' => '',
            'created-datetime' => '2024-01-02T03:04:05Z',
            'tags' => ',post,',
        ], ['name-first-name' => 'Malformed row']];
        $beforeMalformedSync = $service->contacts($ownerId);
        $malformedResponse = $controller->sync(new Request('POST', '/app/contacts/sync', [], [], [], '127.0.0.1', 'Contacts workspace UI test'));
        $malformedFlash = Flash::take();
        $suite->same(303, $malformedResponse->status);
        $suite->true(str_contains((string) ($malformedFlash['message'] ?? ''), 'Diagnostic: invalid_contact_identifier_user_row_2.'));
        $suite->true(str_contains((string) ($malformedFlash['message'] ?? ''), 'user address-book contacts response row 2'));
        $suite->true(str_contains((string) ($malformedFlash['message'] ?? ''), 'id-fields[unique-id=absent; unique_id=absent; id=absent]'));
        $suite->true(str_contains((string) ($malformedFlash['message'] ?? ''), 'fields[name-first-name]'));
        $suite->true(!str_contains((string) ($malformedFlash['message'] ?? ''), 'Malformed row'));
        $suite->same($beforeMalformedSync, $service->contacts($ownerId));
    } finally {
        $_SESSION = $savedSession;
    }
});

$suite->run('settings validation preserves blank secret fields', function () use ($suite): void {
    $current = SettingsRepository::defaults();
    $current['netsapiens']['api_key'] = 'keep-this-key';
    $input = [
        'app_name' => 'SMSApp', 'timezone' => 'Asia/Manila', 'public_url' => 'https://sms.example.invalid/smsapp', 'base_url' => 'https://pbx.example.invalid',
        'api_version_path' => '/ns-api/v2', 'auth_mode' => 'api_key', 'verify_tls' => '1',
        'media_hosts' => "core2-nyc.dynalink.net\nmedia.example.invalid",
        'connect_timeout' => '5', 'request_timeout' => '20', 'rate_limit_per_minute' => '60',
        'api_key' => '', 'client_secret' => '', 'password' => '', 'client_id' => '',
        'username' => '', 'default_domain' => '', 'reseller' => '',
    ];
    $result = (new SettingsValidator())->validate($input, $current);
    $suite->same([], $result['errors']);
    $suite->same('keep-this-key', $result['settings']['netsapiens']['api_key']);
    $suite->same(['core2-nyc.dynalink.net', 'media.example.invalid'], $result['settings']['netsapiens']['media_hosts']);
    $suite->same('https://sms.example.invalid/smsapp', $result['settings']['app']['public_url']);
    $suite->true(in_array('app.timezone', $result['changed'], true));
    $httpPublicUrl = (new SettingsValidator())->validate(array_replace($input, ['public_url' => 'http://sms.example.invalid/smsapp/']), $current);
    $suite->same([], $httpPublicUrl['errors']);
    $suite->same('http://sms.example.invalid/smsapp', $httpPublicUrl['settings']['app']['public_url']);
    foreach (['ftp://sms.example.invalid', 'http://user:pass@sms.example.invalid', 'http://sms.example.invalid/?q=1', 'http://sms.example.invalid/#fragment', 'http://sms.example.invalid/../other'] as $badUrl) {
        $invalidPublicUrl = (new SettingsValidator())->validate(array_replace($input, ['public_url' => $badUrl]), $current);
        $suite->true(in_array('Enter a canonical public HTTP or HTTPS app URL without credentials, query, or fragment.', $invalidPublicUrl['errors'], true));
    }
    $invalidMediaHost = (new SettingsValidator())->validate(array_replace($input, ['media_hosts' => 'https://core2-nyc.dynalink.net/path']), $current);
    $suite->true(in_array('Enter up to 10 exact media hostnames (DNS names only), one per line; no scheme, port, or path.', $invalidMediaHost['errors'], true));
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

$suite->run('provider media downloads are TLS-verified, origin/allowlist-scoped, and byte-bounded', function () use ($suite): void {
    $tempFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'smsapp-media-test-' . bin2hex(random_bytes(6)) . '.enc';
    $repository = new SettingsRepository($tempFile, new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $settings = SettingsRepository::defaults();
    $settings['netsapiens']['base_url'] = 'https://pbx.example.invalid';
    $settings['netsapiens']['api_key'] = 'test-api-key';
    $settings['netsapiens']['media_hosts'] = ['media.example.invalid'];
    $repository->save($settings);
    $transport = new FakeHttpTransport(static function (string $method, string $url, array $headers): HttpResponse {
        return new HttpResponse(200, ['content-type' => 'image/jpeg'], 'private-image-bytes');
    });
    $client = new NetSapiensClient($repository, $transport, new MemoryTokenCache(), new NoopRateLimiter(), new Logger(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'smsapp-test.log'));
    $safeUrl = 'https://pbx.example.invalid/ns-api/v2/file-access?token=temporary';
    $suite->same(['mime_type' => 'image/jpeg', 'bytes' => 'private-image-bytes'], $client->fetchProviderMedia($safeUrl));
    $suite->same('GET', $transport->requests[0]['method'] ?? null);
    $suite->same($safeUrl, $transport->requests[0]['url'] ?? null);
    $suite->true(in_array('Authorization: Bearer test-api-key', $transport->requests[0]['headers'] ?? [], true));
    $externalUrl = 'https://media.example.invalid/ns-api/?object=message&action=read_media&auth=signed-test-token';
    $suite->same(['mime_type' => 'image/jpeg', 'bytes' => 'private-image-bytes'], $client->fetchProviderMedia($externalUrl));
    $suite->same($externalUrl, $transport->requests[1]['url'] ?? null);
    $suite->true(!array_filter(
        $transport->requests[1]['headers'] ?? [],
        static fn (string $header): bool => str_starts_with(strtolower($header), 'authorization:')
    ));
    foreach ([
        'http://pbx.example.invalid/file-access',
        'https://pbx.example.invalid.evil.invalid/file-access',
        'https://user@pbx.example.invalid/file-access',
        'https://other.example.invalid/file-access',
        'https://media.example.invalid.evil.invalid/file-access',
        '/ns-api/v2/file-access',
    ] as $unsafeUrl) {
        $suite->same(null, $client->fetchProviderMedia($unsafeUrl));
    }
    $suite->same(2, count($transport->requests));
    $largeTransport = new FakeHttpTransport(static fn (): HttpResponse => new HttpResponse(
        200,
        ['content-type' => 'image/jpeg'],
        str_repeat('x', 10_485_761)
    ));
    $largeClient = new NetSapiensClient($repository, $largeTransport, new MemoryTokenCache(), new NoopRateLimiter(), new Logger(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'smsapp-test.log'));
    $suite->same(null, $largeClient->fetchProviderMedia($safeUrl));
    @unlink($tempFile);
});

$suite->run('NetSapiens send failure logs status and MMS kind without response or message content', function () use ($suite): void {
    $settingsFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'smsapp-send-log-settings-' . bin2hex(random_bytes(6)) . '.enc';
    $logFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'smsapp-send-log-' . bin2hex(random_bytes(6)) . '.log';
    $repository = new SettingsRepository($settingsFile, new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $settings = SettingsRepository::defaults();
    $settings['netsapiens']['base_url'] = 'https://pbx.example.invalid';
    $settings['netsapiens']['api_key'] = 'test-api-key';
    $repository->save($settings);
    $transport = new FakeHttpTransport(static fn (): HttpResponse => new HttpResponse(
        422,
        [],
        '{"error":"sensitive provider detail","recipient":"15551234567"}'
    ));
    $client = new NetSapiensClient($repository, $transport, new MemoryTokenCache(), new NoopRateLimiter(), new Logger($logFile));
    try {
        $client->sendMessage('example.invalid', 'alice', null, [
            'type' => 'mms',
            'destination' => '15551234567',
            'from-number' => '15557654321',
            'message' => 'sensitive typed message',
            'data' => 'sensitive image bytes',
        ]);
        throw new RuntimeException('The simulated provider rejection was not raised.');
    } catch (NetSapiensException $exception) {
        $suite->same('provider_error', $exception->errorCode);
        $suite->same(422, $exception->httpStatus);
    }
    $log = is_file($logFile) ? (string) file_get_contents($logFile) : '';
    $suite->true(str_contains($log, '"http_status":422'));
    $suite->true(str_contains($log, '"media_kind":"mms"'));
    $suite->true(!str_contains($log, 'sensitive provider detail'));
    $suite->true(!str_contains($log, 'sensitive typed message'));
    $suite->true(!str_contains($log, 'sensitive image bytes'));
    $suite->true(!str_contains($log, '15551234567'));
    @unlink($settingsFile);
    @unlink($logFile);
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
    $client->listMessages('example.invalid', 'alice', 'session-client', 3, 9);
    $suite->true(str_contains($transport->requests[array_key_last($transport->requests)]['url'], '/messagesessions/session-client/messages?limit=3&start=9'));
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
    $notificationPreferences = new NotificationService($pdo);
    $notificationPreferences->savePreferences(1, true);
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
    $notificationQuery = $pdo->prepare(
        'SELECT n.status, COUNT(*) AS total FROM smtp_notifications n
         JOIN messages m ON m.id = n.message_id WHERE m.ns_message_id = :message_id GROUP BY n.status'
    );
    $notificationQuery->execute([':message_id' => 'phase2-message-1']);
    $queuedNotification = $notificationQuery->fetch();
    $suite->same('queued', $queuedNotification['status'] ?? null);
    $suite->same(1, (int) ($queuedNotification['total'] ?? 0));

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
    $settings['app']['public_url'] = 'http://sms.example.invalid/smsapp';
    $repository->save($settings);
    $httpSubscription = $manager->create(1, 'messagesession', ['ns_user' => 'alice', 'ns_domain' => 'example.invalid']);
    $httpCall = $provider->calls[array_key_last($provider->calls)] ?? [];
    $suite->true(str_starts_with((string) ($httpCall['payload']['post-url'] ?? ''), 'http://sms.example.invalid/smsapp/webhooks/'));
    $manager->delete(1, (int) $httpSubscription['id']);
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
    $notificationCount = $pdo->prepare('SELECT COUNT(*) FROM smtp_notifications WHERE message_id = (SELECT id FROM messages WHERE ns_message_id = :id)');
    $notificationCount->execute([':id' => 'phase2-reconcile-message']);
    $suite->same(0, (int) $notificationCount->fetchColumn());
    $suite->true(count($provider->calls) >= 2);
});

$suite->run('inbox shows full escaped previews and aligns messages using the conversation number', function () use ($suite): void {
    $pdo = phase4Database();
    $incomingId = insertPhase5InboundMessage($pdo, 1, 'inbox-alignment', 'Other party says "hello" <there>', '15551234567', '15557654321', 'example.invalid', '2026-12-15T00:00:00Z');
    $pdo->exec("UPDATE messages SET direction = 'outbound' WHERE id = " . $incomingId);
    $pdo->exec("INSERT INTO messages (owner_user_id, session_id, ns_message_id, direction, text, from_num, to_num, occurred_at, created_at, updated_at)
        VALUES (1, 'phase5-session-inbox-alignment', 'inbox-alignment-out', 'inbound', 'My reply', '15557654321', '15551234567', '2026-12-14', '2026-12-14', '2026-12-14')");
    $provider = new FakeMessagingProvider();
    $processor = new WebhookEventProcessor($pdo, new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $savedSession = $_SESSION;
    $_SESSION['user_id'] = 1;
    $_SESSION['auth_version'] = 1;
    $_SESSION['last_activity'] = time();
    try {
        $controller = new \SmsApp\Http\Controllers\InboxController(
            new InboxService($pdo), new OutboundService($pdo, new MediaStorage($pdo)), new MessageSyncService($pdo, $provider, $processor),
            new Auth($pdo, new Csrf()), new View(dirname(__DIR__) . '/app/views'), 'Test'
        );
        $html = $controller->index(new Request('GET', '/app/inbox', ['session' => 'phase5-session-inbox-alignment'], [], [], '127.0.0.1', 'test'))->body;
        $suite->true(str_contains($html, 'class="message-item message-inbound" data-message-id="' . $incomingId . '"'));
        $suite->true(str_contains($html, 'class="message-item message-outbound"'));
        $suite->same(2, substr_count($html, 'class="message-date-divider"'));
        $suite->true(str_contains($html, 'data-message-date="2026-12-15"'));
        $suite->true(str_contains($html, 'data-message-date="2026-12-14"'));
        $suite->true(str_contains($html, '>8:00 AM</time>'));
        $suite->true(!str_contains($html, 'class="message-delivery-status'));

        $suite->true(str_contains($html, 'title="Other party says &quot;hello&quot; &lt;there&gt;"'));
        $suite->true(str_contains($html, 'name="session_limit"'));
        $suite->true(str_contains($html, '<option value="100">100</option>'));
    } finally {
        $_SESSION = $savedSession;
    }
});

$suite->run('inbound webhook updates unread state, latest preview, and owner-scoped live notifications', function () use ($suite): void {
    $pdo = phase4Database();
    $oldId = insertPhase5InboundMessage($pdo, 1, 'live-old', 'Old preview', '15551234567', '15557654321', 'example.invalid', '2026-12-15T09:00:00Z');
    $sessionId = 'phase5-session-live-old';
    $pdo->prepare("UPDATE sessions_cache SET last_timestamp = '2026-12-15T09:00:00Z', last_mesg = 'Old preview', last_status = 'read', local_read_status = 'read' WHERE session_id = :id")->execute([':id' => $sessionId]);
    $crypto = new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    $secret = str_repeat('c', 64);
    insertPhase2Subscription($pdo, $crypto, 1, 'message', 'live-message-sub', $secret);
    $processor = new WebhookEventProcessor($pdo, $crypto);
    $controller = new WebhookController($pdo, $processor);
    $inbox = new InboxService($pdo);
    $before = $inbox->notificationState(1);
    $suite->same($oldId, $before['newest_id']);
    $event = ['id' => 'live-new', 'messagesession-id' => $sessionId, 'domain' => 'example.invalid', 'user' => 'alice',
        'direction' => 'term', 'from-number' => '15551234567', 'terminating-number' => '15557654321',
        'timestamp' => '2026-12-15 10:00:00', 'text' => 'New preview', 'status' => 'sending'];
    $request = phase2WebhookRequest($secret, 'live-message-sub', [$event]);
    $suite->same(202, $controller->receive($request, ['secret' => $secret])->status);
    $filters = ['folder' => 'inbox', 'q' => '', 'status' => 'all', 'type' => 'all'];
    $session = $inbox->pageSessions(1, $filters)['sessions'][0];
    $suite->same('New preview', $session['last_mesg']);
    $suite->same('unread', $session['current_status']);
    $thread = $inbox->thread(1, $sessionId, $filters);
    $suite->same('live-new', $thread['messages'][array_key_last($thread['messages'])]['ns_message_id']);
    $suite->same('received', $thread['messages'][array_key_last($thread['messages'])]['inbox_status']);
    $newestPage = $inbox->thread(1, $sessionId, $filters, null, 1);
    $suite->same('live-new', $newestPage['messages'][0]['ns_message_id']);
    $suite->true($newestPage['has_older']);
    $olderPage = $inbox->thread(1, $sessionId, $filters, $newestPage['older_cursor'], 1);
    $suite->same('live-old', $olderPage['messages'][0]['ns_message_id']);
    $state = $inbox->notificationState(1, $oldId);
    $suite->same(1, $state['new_count']);
    $suite->same(1, $state['unread_count']);
    $suite->same(0, $inbox->notificationState(2, 0)['new_count']);
    $inbox->setReadStatus(1, $sessionId, false);
    $controller->receive($request, ['secret' => $secret]);
    $suite->same(0, $inbox->notificationState(1, $state['newest_id'])['new_count']);
    $suite->same(0, $inbox->notificationState(1)['unread_count']);
});

$suite->run('provider history status distinguishes sent from delivery and failure', function () use ($suite): void {
    $pdo = phase4Database();
    insertPhase5InboundMessage($pdo, 1, 'status-source', 'Incoming', '15551234567', '15557654321');
    $sessionId = 'phase5-session-status-source';
    $insert = $pdo->prepare("INSERT INTO messages (owner_user_id, session_id, ns_message_id, direction, type, status, text, occurred_at, source, created_at, updated_at)
        VALUES (1, :session, :message, 'outbound', 'sms', :status, 'Outbound', :time, 'reconcile', :time, :time)");
    $insert->execute([':session' => $sessionId, ':message' => 'status-source-sent', ':status' => 'unknown', ':time' => '2026-12-15T10:00:00Z']);
    $insert->execute([':session' => $sessionId, ':message' => 'status-source-failed', ':status' => 'failed', ':time' => '2026-12-15T11:00:00Z']);
    $filters = ['folder' => 'inbox', 'q' => '', 'status' => 'all', 'type' => 'all'];
    $statuses = array_column((new InboxService($pdo))->thread(1, $sessionId, $filters)['messages'], 'inbox_status', 'ns_message_id');
    $suite->same('sent', $statuses['status-source-sent']);
    $suite->same('failed', $statuses['status-source-failed']);
});

$suite->run('inbox notification polling preserves idle timeout and contact name visibility', function () use ($suite): void {
    $pdo = phase4Database();
    $otherId = insertPhase5Owner($pdo, 'other-owner-live', 'other-live@example.invalid', 'bob', 'other.invalid', '15550002222');
    $contacts = new ContactsService($pdo, new FakeMessagingProvider());
    $contacts->createContact($otherId, phase6ContactInput(['first_name' => 'Private', 'last_name' => 'Other', 'work_phone' => '15551234567']), 'app_shared');
    $resolver = new \SmsApp\Messaging\ContactNameResolver($pdo);
    $suite->same('', $resolver->nameForNumber(1, '15551234567'));
    $suite->same('Private Other', $resolver->nameForNumber($otherId, '15551234567'));
    $savedSession = $_SESSION;
    $_SESSION['user_id'] = 1;
    $_SESSION['auth_version'] = 1;
    $_SESSION['last_activity'] = time() - 60;
    $originalActivity = $_SESSION['last_activity'];
    try {
        $provider = new FakeMessagingProvider();
        $processor = new WebhookEventProcessor($pdo, new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        $controller = new \SmsApp\Http\Controllers\InboxController(
            new InboxService($pdo), new OutboundService($pdo, new MediaStorage($pdo)), new MessageSyncService($pdo, $provider, $processor),
            new Auth($pdo, new Csrf()), new View(dirname(__DIR__) . '/app/views'), 'Test'
        );
        $response = $controller->notificationState(new Request('GET', '/app/inbox/notification-state', [], [], [], '127.0.0.1', 'test'));
        $suite->same(200, $response->status);
        $suite->same('no-store, private', $response->headers['Cache-Control'] ?? null);
        $suite->same($originalActivity, $_SESSION['last_activity']);
        $_SESSION = [];
        $suite->throws(static fn () => (new Auth($pdo, new Csrf()))->requireUser(false));
    } finally { $_SESSION = $savedSession; }
});

$suite->run('inbox reconciliation can fetch more than 25 sessions with a bounded limit', function () use ($suite): void {
    $pdo = phase4Database();
    $provider = new FakeMessagingProvider();
    for ($i = 1; $i <= 35; $i++) {
        $provider->messageSessions[] = [
            'messagesession-id' => 'more-sessions-' . $i,
            'domain' => 'example.invalid', 'user' => 'alice',
        ];
    }
    $processor = new WebhookEventProcessor($pdo, new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $sync = new MessageSyncService($pdo, $provider, $processor);
    $suite->same(25, $sync->reconcile(1)['sessions']);
    $suite->same(35, $sync->reconcile(1, 50)['sessions']);
    $listCalls = array_values(array_filter($provider->calls, static fn (array $call): bool => $call['operation'] === 'listMessageSessions'));
    $suite->same(25, $listCalls[0]['limit'] ?? null);
    $suite->same(50, $listCalls[1]['limit'] ?? null);
    $sync->reconcile(1, 500);
    $listCalls = array_values(array_filter($provider->calls, static fn (array $call): bool => $call['operation'] === 'listMessageSessions'));
    $suite->same(100, $listCalls[2]['limit'] ?? null);
});

$suite->run('provider MMS images import to private owner-scoped storage from reconciliation, history, and webhooks', function () use ($suite): void {
    $pdo = phase4Database();
    $provider = new FakeMessagingProvider();
    $now = gmdate('Y-m-d\\TH:i:s\\Z');
    $sessionId = 'provider-media-import-session';
    $fileAccessUrl = 'https://pbx.example.invalid/ns-api/v2/file-access?sig=temporary';
    $jpegBytes = base64_decode('/9j/4AAQSkZJRgABAQEAYABgAAD//gA7Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2NjIpLCBxdWFsaXR5ID0gODAK/9sAQwAGBAUGBQQGBgUGBwcGCAoQCgoJCQoUDg8MEBcUGBgXFBYWGh0lHxobIxwWFiAsICMmJykqKRkfLTAtKDAlKCko/9sAQwEHBwcKCAoTCgoTKBoWGigoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgo/8AAEQgAAgACAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6SlpqeoqaqysrS1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebm6Onq8fLz9PX29/j5+v/EAB8AAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2eHl6g4SFhoeIiYqSk5SVlpeYmZqio6SlpqeoqaqysrS1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebm6Onq8fLz9PX29/j5+v/aAAwDAQACEQMRAD8A4Oiiiv1E+PP/2Q==', true);
    $hasImageProcessing = function_exists('getimagesizefromstring') && function_exists('imagecreatefromstring')
        && function_exists('imagecreatetruecolor') && function_exists('imagecolorallocate')
        && function_exists('imagefilledrectangle') && function_exists('imagecopyresampled')
        && function_exists('imagejpeg');
    if (!is_string($jpegBytes) || ($hasImageProcessing && !is_array(@getimagesizefromstring($jpegBytes)))) {
        throw new RuntimeException('The provider image fixture could not be decoded.');
    }
    $provider->messageSessions = [[
        'messagesession-id' => $sessionId,
        'domain' => 'example.invalid',
        'user' => 'alice',
        'messagesession-remote' => '15551234567',
        'messagesession-sms-number' => '15557654321',
        'messagesession-last-timestamp' => $now,
        'messagesession-last-type' => 'mms',
    ]];
    $provider->messagesBySession[$sessionId] = [[
        'id' => 'provider-media-import-message',
        'messagesession-id' => $sessionId,
        'domain' => 'example.invalid',
        'user' => 'alice',
        'direction' => 'outbound',
        'type' => 'mms',
        'status' => 'sent',
        'text' => 'Photo',
        'from-number' => '15557654321',
        'terminating-number' => '15551234567',
        'media-type' => 'image/jpeg',
        'media-size' => strlen($jpegBytes),
        'file-access-url' => $fileAccessUrl,
        'timestamp' => $now,
    ], [
        'id' => 'provider-media-import-missing-url',
        'messagesession-id' => $sessionId,
        'domain' => 'example.invalid',
        'user' => 'alice',
        'direction' => 'inbound',
        'type' => 'mms',
        'status' => 'received',
        'text' => '',
        'from-number' => '15551234567',
        'terminating-number' => '15557654321',
        'media-type' => 'image/jpeg',
        'media-size' => 1234,
        'timestamp' => gmdate('Y-m-d\\TH:i:s\\Z', time() - 60),
    ]];
    $provider->providerMediaAssets[$fileAccessUrl] = ['mime_type' => 'image/jpeg', 'bytes' => $jpegBytes];
    $processor = new WebhookEventProcessor($pdo, new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $sync = new MessageSyncService($pdo, $provider, $processor);
    $sync->reconcile(1);
    $suite->same([$fileAccessUrl], $provider->providerMediaCalls);
    $messageId = (int) $pdo->query("SELECT id FROM messages WHERE ns_message_id = 'provider-media-import-message'")->fetchColumn();
    $result = $pdo->query('SELECT result FROM message_media_import_attempts WHERE message_id = ' . $messageId)->fetchColumn();
    $attemptedAt = $pdo->query('SELECT attempted_at FROM message_media_import_attempts WHERE message_id = ' . $messageId)->fetchColumn();
    $suite->true(is_string($attemptedAt) && preg_match('/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}Z$/D', $attemptedAt) === 1);
    $missingUrlMessageId = (int) $pdo->query("SELECT id FROM messages WHERE ns_message_id = 'provider-media-import-missing-url'")->fetchColumn();
    $missingUrlResult = $pdo->query('SELECT result FROM message_media_import_attempts WHERE message_id = ' . $missingUrlMessageId)->fetchColumn();
    $suite->same('unavailable', $missingUrlResult);
    if ($hasImageProcessing) {
        $suite->same('imported', $result);
        $media = new MediaStorage($pdo);
        $suite->true($media->hasMessageMedia(1, $messageId));
        $suite->true($media->hasAvailableMessageMedia(1, $messageId));
        $linkedMediaId = (int) $pdo->query('SELECT media_id FROM message_media WHERE owner_user_id = 1 AND message_id = ' . $messageId)->fetchColumn();
        $suite->true($linkedMediaId > 0);
        $suite->same(false, $media->linkProviderImageToMessage(2, $messageId, $linkedMediaId));
        $suite->true(is_array($media->preview(1, $linkedMediaId)));
        $suite->same(null, $media->preview(2, $linkedMediaId));
        $thread = (new InboxService($pdo, $media))->thread(1, $sessionId, [
            'folder' => 'inbox', 'q' => '', 'status' => 'all', 'type' => 'all',
        ]);
        $linkedThreadMessage = array_values(array_filter(
            $thread['messages'],
            static fn (array $item): bool => ($item['ns_message_id'] ?? '') === 'provider-media-import-message'
        ))[0] ?? [];
        $suite->same($linkedMediaId, (int) ($linkedThreadMessage['media_files'][0]['id'] ?? 0));
        $pdo->prepare('DELETE FROM message_media WHERE owner_user_id = 1 AND message_id = :message_id AND media_id = :media_id')
            ->execute([':message_id' => $messageId, ':media_id' => $linkedMediaId]);
        $media->removeIfUnattached(1, $linkedMediaId);
    } else {
        $suite->same('rejected', $result);
        $suite->same(false, (new MediaStorage($pdo))->hasMessageMedia(1, $messageId));
    }
    $pdo->exec("UPDATE message_media_import_attempts SET attempted_at = '2000-01-01T00:00:00Z', result = 'unavailable' WHERE message_id = " . $messageId);
    $sync->reconcile(1);
    $suite->same(2, count($provider->providerMediaCalls));
    if ($hasImageProcessing) {
        $retryMediaId = (int) $pdo->query('SELECT media_id FROM message_media WHERE owner_user_id = 1 AND message_id = ' . $messageId)->fetchColumn();
        $suite->true($retryMediaId > 0);
        $pdo->prepare('DELETE FROM message_media WHERE owner_user_id = 1 AND message_id = :message_id AND media_id = :media_id')
            ->execute([':message_id' => $messageId, ':media_id' => $retryMediaId]);
        (new MediaStorage($pdo))->removeIfUnattached(1, $retryMediaId);
    }
    $pdo->exec("UPDATE message_media_import_attempts SET attempted_at = '2000-01-01T00:00:00Z', result = 'unavailable' WHERE message_id = " . $messageId);
    $historyPage = $sync->loadOlderMessages(1, $sessionId, 1);
    $suite->same(2, $historyPage['provider_count']);
    $suite->same(3, count($provider->providerMediaCalls));
    if ($hasImageProcessing) {
        $historyMediaId = (int) $pdo->query('SELECT media_id FROM message_media WHERE owner_user_id = 1 AND message_id = ' . $messageId)->fetchColumn();
        $suite->true($historyMediaId > 0);
        $pdo->prepare('DELETE FROM message_media WHERE owner_user_id = 1 AND message_id = :message_id AND media_id = :media_id')
            ->execute([':message_id' => $messageId, ':media_id' => $historyMediaId]);
        (new MediaStorage($pdo))->removeIfUnattached(1, $historyMediaId);
    }
    $missingUrlRetry = $sync->retryProviderMediaForMessage(1, $missingUrlMessageId);
    $suite->same('missing_url', $missingUrlRetry);
    $missingUrlRetryResult = $pdo->query('SELECT result FROM message_media_import_attempts WHERE message_id = ' . $missingUrlMessageId)->fetchColumn();
    $suite->same('unavailable', $missingUrlRetryResult);
    $targetedRetry = $sync->retryProviderMediaForMessage(1, $messageId);
    $suite->same($hasImageProcessing ? 'imported' : 'rejected', $targetedRetry);
    if ($hasImageProcessing) {
        $targetedMediaId = (int) $pdo->query('SELECT media_id FROM message_media WHERE owner_user_id = 1 AND message_id = ' . $messageId)->fetchColumn();
        $suite->true($targetedMediaId > 0);
        $pdo->prepare('DELETE FROM message_media WHERE owner_user_id = 1 AND message_id = :message_id AND media_id = :media_id')
            ->execute([':message_id' => $messageId, ':media_id' => $targetedMediaId]);
        (new MediaStorage($pdo))->removeIfUnattached(1, $targetedMediaId);
    }
    $suite->true(!str_contains((string) $pdo->query('SELECT text FROM messages WHERE id = ' . $messageId)->fetchColumn(), 'file-access'));

    $webhookFileUrl = 'https://pbx.example.invalid/ns-api/v2/file-access?sig=webhook';
    $provider->providerMediaAssets[$webhookFileUrl] = ['mime_type' => 'image/jpeg', 'bytes' => $jpegBytes];
    $webhookCrypto = new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    $subscription = insertPhase2Subscription($pdo, $webhookCrypto, 1, 'message', 'provider-media-sub', 'provider-media-secret');
    $webhookProcessor = new WebhookEventProcessor($pdo, $webhookCrypto, $provider);
    $webhookEvent = [
        'id' => 'provider-media-webhook-message',
        'messagesession-id' => 'provider-media-webhook-session',
        'domain' => 'example.invalid',
        'user' => 'alice',
        'direction' => 'inbound',
        'type' => 'mms',
        'status' => 'received',
        'text' => '',
        'from-number' => '15551234567',
        'terminating-number' => '15557654321',
        'media-type' => 'image/jpeg',
        'media-size' => strlen($jpegBytes),
        'file-access-url' => $webhookFileUrl,
        'timestamp' => $now,
    ];
    $suite->same(1, $webhookProcessor->enqueueBatch($subscription, [$webhookEvent])['accepted']);
    $suite->same(1, $webhookProcessor->processPending(1, 10)['processed']);
    $suite->same([$fileAccessUrl, $fileAccessUrl, $fileAccessUrl, $fileAccessUrl, $webhookFileUrl], $provider->providerMediaCalls);
    $webhookMessageId = (int) $pdo->query("SELECT id FROM messages WHERE ns_message_id = 'provider-media-webhook-message'")->fetchColumn();
    $webhookImportResult = $pdo->query('SELECT result FROM message_media_import_attempts WHERE message_id = ' . $webhookMessageId)->fetchColumn();
    if ($hasImageProcessing) {
        $suite->same('imported', $webhookImportResult);
        $webhookMediaId = (int) $pdo->query('SELECT media_id FROM message_media WHERE owner_user_id = 1 AND message_id = ' . $webhookMessageId)->fetchColumn();
        $suite->true($webhookMediaId > 0);
        $webhookThread = (new InboxService($pdo, new MediaStorage($pdo)))->thread(1, 'provider-media-webhook-session', [
            'folder' => 'inbox', 'q' => '', 'status' => 'all', 'type' => 'all',
        ]);
        $suite->same($webhookMediaId, (int) ($webhookThread['messages'][0]['media_files'][0]['id'] ?? 0));
        $pdo->prepare('DELETE FROM message_media WHERE owner_user_id = 1 AND message_id = :message_id AND media_id = :media_id')
            ->execute([':message_id' => $webhookMessageId, ':media_id' => $webhookMediaId]);
        (new MediaStorage($pdo))->removeIfUnattached(1, $webhookMediaId);
    } else {
        $suite->same('rejected', $webhookImportResult);
    }
});

$suite->run('provider message history pages are bounded, incremental, and owner-scoped', function () use ($suite): void {
    $pdo = phase4Database();
    $now = '2026-12-15T00:00:00Z';
    $pdo->prepare(
        'INSERT INTO sessions_cache (owner_user_id, ns_domain, session_id, remote, smsani, last_timestamp, created_at, updated_at)
         VALUES (1, \'example.invalid\', \'history-page-session\', \'15551234567\', \'15557654321\', :last_timestamp, :created, :updated)'
    )->execute([':last_timestamp' => $now, ':created' => $now, ':updated' => $now]);
    $provider = new FakeMessagingProvider();
    for ($index = 1; $index <= 30; $index++) {
        $provider->messagesBySession['history-page-session'][] = [
            'id' => 'history-page-message-' . $index,
            'messagesession-id' => 'history-page-session',
            'domain' => 'example.invalid',
            'user' => 'alice',
            'type' => 'sms',
            'direction' => 'term',
            'timestamp' => '2026-12-15T00:00:' . str_pad((string) $index, 2, '0', STR_PAD_LEFT) . 'Z',
            'text' => 'History message ' . $index,
            'status' => 'received',
            'from-number' => '15551234567',
            'terminating-number' => '15557654321',
        ];
    }
    $processor = new WebhookEventProcessor($pdo, new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $sync = new MessageSyncService($pdo, $provider, $processor);
    $suite->same(true, $sync->hasLinkedIdentity(1));
    $suite->same(false, $sync->hasLinkedIdentity(2));
    $firstPage = $sync->loadOlderMessages(1, 'history-page-session', 1);
    $suite->same(25, $firstPage['provider_count']);
    $suite->same(25, $firstPage['applied_count']);
    $suite->same(true, $firstPage['has_more']);
    $suite->same(26, $firstPage['next_start']);
    $suite->same(1, $provider->calls[array_key_last($provider->calls)]['start'] ?? null);
    $suite->same(25, $provider->calls[array_key_last($provider->calls)]['limit'] ?? null);

    $lastPage = $sync->loadOlderMessages(1, 'history-page-session', $firstPage['next_start']);
    $suite->same(5, $lastPage['provider_count']);
    $suite->same(5, $lastPage['applied_count']);
    $suite->same(false, $lastPage['has_more']);
    $suite->same(31, $lastPage['next_start']);
    $suite->same(30, (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE session_id = 'history-page-session'")->fetchColumn());
    $suite->throws(static fn () => $sync->loadOlderMessages(2, 'history-page-session', 1));
    $suite->throws(static fn () => $sync->loadOlderMessages(1, '../bad-session', 1));
    $suite->throws(static fn () => $sync->loadOlderMessages(1, 'not-an-owned-session', 1));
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
    $stopTime = $base->modify('+2 seconds')->format('Y-m-d\TH:i:s\Z');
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

    $startTime = $base->modify('+12 seconds')->format('Y-m-d\TH:i:s\Z');
    $startMessage = insertPhase5InboundMessage($database, 1, 'phase5-start-message', 'START', '15551234567', '15557654321', 'example.invalid', $startTime);
    $startResult = $automation->processMessage(1, $startMessage, $startTime);
    $suite->same('start', $startResult['kind']);
    $suite->same('queued', $startResult['status']);
    $suite->same(true, $outbound->consentState(1, '15557654321', '15551234567')['opted_in']);
    $suite->same($startResult['scheduled_message_id'], $automation->processMessage(1, $startMessage, $startTime)['scheduled_message_id']);

    $helpTime = $base->modify('+14 seconds')->format('Y-m-d\TH:i:s\Z');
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
    $customHelpMessage = insertPhase5InboundMessage($database, 1, 'phase5-custom-help-message', 'HELP with account question', '15557654322', '15557654321', 'example.invalid', $customHelpTime);
    $customHelp = $automation->processMessage(1, $customHelpMessage, $customHelpTime);
    $suite->same('help', $customHelp['kind']);
    $suite->same('queued', $customHelp['status']);
    $suite->same(false, $outbound->consentState(1, '15557654321', '15557654322')['opted_in']);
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
    $now = gmdate('Y-m-d\TH:i:s\Z');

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

$suite->run('Phase 5 auto-replies need no recorded opt-in but remain blocked by opt-out at enqueue and send time', function () use ($suite): void {
    $database = phase4Database();
    $media = new MediaStorage($database);
    $outbound = new OutboundService($database, $media);
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $nowSql = $now->format('Y-m-d\TH:i:s\Z');
    $today = $now->format('Y-m-d');
    insertPhase5Rule($database, 1, '15557654321', 'Appointment details', 50, 'date_range', 'UTC', 'Please contact the office for an appointment.', ['appointment'], 0, $today, $today);
    $automation = new InboundAutomationService($database);

    // Neither recipient has a recorded opt-in. A queued reply is blocked if a STOP arrives,
    // while the other recipient's reply is allowed through to the worker.
    $message = insertPhase5InboundMessage($database, 1, 'phase5-optout-before-send', 'appointment details', '15551234567', '15557654321', 'example.invalid', $nowSql);
    $queued = $automation->processMessage(1, $message, $nowSql);
    $suite->same('queued', $queued['status']);
    $allowedAt = $now->modify('+1 second')->format('Y-m-d\TH:i:s\Z');
    $allowedMessage = insertPhase5InboundMessage($database, 1, 'phase5-auto-reply-no-opt-in', 'appointment', '15557654322', '15557654321', 'example.invalid', $allowedAt);
    $allowed = $automation->processMessage(1, $allowedMessage, $allowedAt);
    $suite->same('queued', $allowed['status']);

    $outbound->recordConsent(1, '15557654321', '15551234567', 'opted_out', 'STOP received after queue', 'Recipient requested no more service messages.', '192.0.2.20');
    $provider = new FakeMessagingProvider();
    $worker = new OutboundWorker($database, $provider, $media);
    $result = $worker->run(10, $now->modify('+10 seconds'));
    $suite->same(1, $result['failed']);
    $suite->same(1, $result['sent']);
    $suite->same(1, count($provider->calls));
    $suite->same('15557654322', $provider->calls[0]['payload']['destination'] ?? null);
    $scheduled = $database->prepare('SELECT status, last_error_code FROM scheduled_messages WHERE id = :id');
    $scheduled->execute([':id' => (int) $queued['scheduled_message_id']]);
    $row = $scheduled->fetch(PDO::FETCH_ASSOC);
    $suite->same('failed', $row['status'] ?? null);
    $suite->same('recipient_opted_out', $row['last_error_code'] ?? null);
    $suite->same('failed', $database->query('SELECT status FROM auto_reply_events WHERE message_id = ' . $message)->fetchColumn());
    $suite->same('sent', $database->query('SELECT status FROM auto_reply_events WHERE message_id = ' . $allowedMessage)->fetchColumn());

    $later = $now->modify('+11 seconds')->format('Y-m-d\TH:i:s\Z');
    $blockedMessage = insertPhase5InboundMessage($database, 1, 'phase5-optout-suppresses-new-rule', 'appointment', '15551234567', '15557654321', 'example.invalid', $later);
    $blocked = $automation->processMessage(1, $blockedMessage, $later);
    $suite->same('suppressed', $blocked['status']);
    $suite->same('recipient_opted_out', $database->query('SELECT detail_code FROM auto_reply_events WHERE message_id = ' . $blockedMessage)->fetchColumn());
    $suite->same(0, (int) $database->query('SELECT COUNT(*) FROM scheduled_messages WHERE source_message_id = ' . $blockedMessage)->fetchColumn());
});

$suite->run('Phase 8 owner dashboards and reports isolate tenants, aggregate delivery state, and neutralize CSV formulas', function () use ($suite): void {
    $reportPdo = phase4Database();
    $ownerTwo = insertPhase5Owner($reportPdo, 'phase8-bob', 'phase8-bob@example.invalid', 'bob', 'other.invalid', '15550001111');
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $old = gmdate('Y-m-d\TH:i:s\Z', time() - 100 * 86400);

    $ownerOneInbound = insertPhase5InboundMessage($reportPdo, 1, 'phase8-owner-one-inbound', 'private owner one', '15551234567', '15557654321', 'example.invalid', $now);
    $ownerOneOutbound = insertPhase5InboundMessage($reportPdo, 1, 'phase8-owner-one-outbound', 'outbound count', '15551234567', '15557654321', 'example.invalid', $now);
    $reportPdo->prepare("UPDATE messages SET direction = 'outbound', status = 'delivered' WHERE id = :id")->execute([':id' => $ownerOneOutbound]);
    $deletedMessage = insertPhase5InboundMessage($reportPdo, 1, 'phase8-deleted-message', 'deleted body excluded', '15551234567', '15557654321', 'example.invalid', $now);
    $reportPdo->prepare('UPDATE messages SET deleted_at = :now WHERE id = :id')->execute([':now' => $now, ':id' => $deletedMessage]);
    $reportPdo->prepare('UPDATE sessions_cache SET local_deleted_at = :now WHERE session_id = :session')->execute([
        ':now' => $now,
        ':session' => 'phase5-session-phase8-deleted-message',
    ]);
    insertPhase5InboundMessage($reportPdo, 1, 'phase8-old-message', 'outside selected window', '15551234567', '15557654321', 'example.invalid', $old);
    $ownerTwoMessage = insertPhase5InboundMessage($reportPdo, $ownerTwo, 'phase8-owner-two-message', 'other tenant content', '15551234567', '15550001111', 'other.invalid', $now);
    $reportPdo->prepare("UPDATE sessions_cache SET last_status = 'unread' WHERE session_id = :session")->execute([
        ':session' => 'phase5-session-phase8-owner-one-inbound',
    ]);
    $reportPdo->prepare("UPDATE sessions_cache SET last_status = 'unread', local_read_status = 'read' WHERE session_id = :session")->execute([
        ':session' => 'phase5-session-phase8-owner-one-outbound',
    ]);
    $reportPdo->prepare("UPDATE messages SET status = '=1+1' WHERE id = :id")->execute([':id' => $ownerOneInbound]);

    $reportPdo->prepare("INSERT INTO contacts_cache (owner_user_id, ns_contact_id, scope, ns_domain, created_at, updated_at)
        VALUES (1, 'phase8-app-contact', 'app_shared', 'example.invalid', :created, :updated)")
        ->execute([':created' => $now, ':updated' => $now]);
    $reportPdo->prepare("INSERT INTO campaigns (owner_user_id, name, sms_number, body, status, created_at, updated_at)
        VALUES (1, 'Phase 8 report campaign', '15557654321', 'test-only campaign', 'paused', :created, :updated)")
        ->execute([':created' => $now, ':updated' => $now]);
    $campaignId = (int) $reportPdo->lastInsertId();
    $reportPdo->prepare("INSERT INTO campaign_recipients (campaign_id, recipient_number, status, created_at, updated_at)
        VALUES (:campaign, '15551234567', 'queued', :created, :updated)")
        ->execute([':campaign' => $campaignId, ':created' => $now, ':updated' => $now]);
    $reportPdo->prepare("INSERT INTO scheduled_messages (owner_user_id, sms_number, recipient_number, body, scheduled_at, timezone, status, created_at, updated_at)
        VALUES (1, '15557654321', '15551234567', 'test-only scheduled body', :scheduled, 'UTC', 'queued', :created, :updated)")
        ->execute([':scheduled' => $now, ':created' => $now, ':updated' => $now]);
    $reportPdo->prepare("INSERT INTO media (owner_user_id, mime_type, extension, original_path, original_size, sha256, created_at)
        VALUES (1, 'image/jpeg', 'jpg', 'private/test.jpg', 10, :hash, :created)")
        ->execute([':hash' => hash('sha256', 'phase8-media'), ':created' => $now]);
    $reportPdo->prepare("INSERT INTO smtp_notifications (owner_user_id, message_id, status, next_attempt_at, created_at, updated_at)
        VALUES (1, :message, 'queued', :created, :created, :created)")
        ->execute([':message' => $ownerOneInbound, ':created' => $now]);

    $webhook = $reportPdo->prepare(
        'INSERT INTO webhook_events (model, dedupe_key, payload_ciphertext, status, received_at, processing_at, owner_user_id)
         VALUES (:model, :dedupe, :payload, :status, :received, :processing, :owner)'
    );
    $webhook->execute([':model' => 'message', ':dedupe' => 'phase8-queued', ':payload' => 'ciphertext', ':status' => 'queued', ':received' => $now, ':processing' => null, ':owner' => 1]);
    $webhook->execute([':model' => 'messagesession', ':dedupe' => 'phase8-processing', ':payload' => 'ciphertext', ':status' => 'processing', ':received' => $now, ':processing' => $now, ':owner' => 1]);
    insertPhase2Subscription($reportPdo, new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)), 1, 'message', 'phase8-subscription', bin2hex(random_bytes(16)));

    $reports = new OperationsReportService($reportPdo);
    $dashboard = $reports->ownerDashboard(1);
    $suite->same(3, $dashboard['conversations']);
    $suite->same(1, $dashboard['unread']);
    $suite->same(2, $dashboard['messages_30d']);
    $suite->same(1, $dashboard['inbound_30d']);
    $suite->same(1, $dashboard['outbound_30d']);
    $suite->same(2, $dashboard['pending_sends']);
    $suite->same(1, $dashboard['active_campaigns']);
    $suite->same(1, $dashboard['contacts']);
    $suite->same(1, $dashboard['notifications_queued']);

    $ownerReport = $reports->ownerReport(1, 7);
    $suite->same(2, $ownerReport['usage']['messages']);
    $suite->same(1, $ownerReport['usage']['contacts_created']);
    $suite->same(1, $ownerReport['usage']['campaigns_created']);
    $suite->same(1, $ownerReport['usage']['scheduled_messages_created']);
    $suite->same(1, $ownerReport['usage']['media_added']);
    $suite->same(1, count($ownerReport['deliveries']['scheduled']));
    $suite->same(1, $ownerReport['deliveries']['scheduled'][0]['total']);
    $suite->same(1, $ownerReport['deliveries']['campaign_recipients'][0]['total']);
    $suite->same(1, $ownerReport['deliveries']['email_notifications'][0]['total']);
    $suite->same(1, $reports->ownerReport($ownerTwo, 7)['usage']['messages']);
    $suite->same(30, $reports->normalizeDays(29));
    $csv = $reports->reportCsv($ownerReport);
    $suite->true(str_contains($csv, "'=1+1"));
    $suite->true(str_contains($csv, 'delivery'));
    $suite->true(str_contains($csv, 'contacts_created'));
    $suite->true(!str_contains($csv, 'private owner one'));
    $suite->true(!str_contains($csv, '15551234567'));

    $reportPdo->prepare("INSERT INTO scheduled_messages (owner_user_id, sms_number, recipient_number, body, scheduled_at, timezone, status, last_error_code, created_at, updated_at)
        VALUES (1, '15557654321', '15551239999', 'test-only uncertain row', :scheduled, 'UTC', 'failed', 'delivery_uncertain', :created, :updated)")
        ->execute([':scheduled' => $now, ':created' => $now, ':updated' => $now]);
    $reportPdo->prepare("INSERT INTO campaign_recipients (campaign_id, recipient_number, status, last_error_code, created_at, updated_at)
        VALUES (:campaign, '15551239998', 'failed', 'delivery_uncertain', :created, :updated)")
        ->execute([':campaign' => $campaignId, ':created' => $now, ':updated' => $now]);
    $overview = $reports->globalOverview();
    $suite->same(2, $overview['active_users']);
    $suite->same(2, $overview['uncertain_sends']);
    $suite->same(1, $overview['queued_webhooks']);
    $suite->same(1, $overview['processing_webhooks']);
    $suite->same(1, $overview['webhook_health']['counts']['queued']);
    $suite->same(1, $overview['webhook_health']['counts']['processing']);
    $suite->same(1, count($overview['webhook_health']['subscriptions']));
    $suite->true(!array_key_exists('callback_secret_ciphertext', $overview['webhook_health']['subscriptions'][0]));
    $suite->same(3, array_sum(array_column($reports->globalReport(7)['daily_messages'], 'total')));

    $_SESSION = [];
    $unauthenticated = new OperationsController($reports, new Auth($reportPdo, new Csrf()), new SmsApp\Http\View(Paths::path('app', 'views')), 'SMSApp');
    $suite->throws(static fn () => $unauthenticated->ownerReports(new Request('GET', '/app/reports', [], [], [], '', '')));

    $_SESSION = ['user_id' => 1, 'auth_version' => 1, 'last_activity' => time()];
    $ownerController = new OperationsController($reports, new Auth($reportPdo, new Csrf()), new SmsApp\Http\View(Paths::path('app', 'views')), 'SMSApp');
    $ownerRequest = new Request('GET', '/app/reports', ['days' => '7'], [], [], '', '');
    $page = $ownerController->ownerReports($ownerRequest);
    $suite->same(200, $page->status);
    $suite->true(str_contains($page->body, 'Delivery and usage reports'));
    $ownerCsv = $ownerController->ownerExport(new Request('GET', '/app/reports.csv', ['days' => '7'], [], [], '', ''));
    $suite->same('text/csv; charset=UTF-8', $ownerCsv->headers['Content-Type'] ?? null);
    $suite->same('private, no-store', $ownerCsv->headers['Cache-Control'] ?? null);
    $suite->true(str_contains($ownerCsv->body, "'=1+1"));
    $suite->throws(static fn () => $ownerController->adminOperations(new Request('GET', '/admin/operations', [], [], [], '', '')));
    $suite->throws(static fn () => $ownerController->adminExport(new Request('GET', '/admin/reports.csv', [], [], [], '', '')));

    $reportPdo->exec("INSERT INTO users (username, email, password_hash, role, status, timezone, created_at, updated_at)
        VALUES ('phase8-admin', 'phase8-admin@example.invalid', 'hash', 'super_admin', 'active', 'UTC', '{$now}', '{$now}')");
    $adminId = (int) $reportPdo->lastInsertId();
    $_SESSION = ['user_id' => $adminId, 'auth_version' => 1, 'last_activity' => time()];
    $adminController = new OperationsController($reports, new Auth($reportPdo, new Csrf()), new SmsApp\Http\View(Paths::path('app', 'views')), 'SMSApp');
    $adminPage = $adminController->adminOperations(new Request('GET', '/admin/operations', ['days' => '30'], [], [], '', ''));
    $suite->same(200, $adminPage->status);
    $suite->true(str_contains($adminPage->body, 'Event and subscription health'));
    $adminCsv = $adminController->adminExport(new Request('GET', '/admin/reports.csv', ['days' => '7'], [], [], '', ''));
    $suite->same('text/csv; charset=UTF-8', $adminCsv->headers['Content-Type'] ?? null);
    $suite->same('private, no-store', $adminCsv->headers['Cache-Control'] ?? null);
    $suite->true(str_contains($adminCsv->body, "'=1+1"));
    $suite->true(str_contains($adminCsv->body, 'delivery'));
    $suite->true(str_contains($adminCsv->body, 'campaign_recipients'));
    $suite->true(str_contains($adminCsv->body, 'usage'));
    $suite->true(str_contains($adminCsv->body, 'media_added'));
    $suite->true(str_contains($adminCsv->body, 'tenant_usage'));
    $_SESSION = [];
});

$suite->run('Phase 8 retention preview, transactional purge, and SQLite secure-delete policy are bounded', function () use ($suite): void {
    $pdo = phase4Database();
    $now = new DateTimeImmutable('2026-12-16T12:00:00Z');
    $nowText = $now->format('Y-m-d\TH:i:s\Z');
    $cutoff = $now->modify('-90 days')->format('Y-m-d\TH:i:s\Z');
    $old = $now->modify('-91 days')->format('Y-m-d\TH:i:s\Z');
    $future = $now->modify('+1 second')->format('Y-m-d\TH:i:s\Z');
    $event = $pdo->prepare(
        'INSERT INTO webhook_events (model, dedupe_key, payload_ciphertext, status, received_at, owner_user_id)
         VALUES (\'message\', :dedupe, :payload, :status, :received, 1)'
    );
    $event->execute([':dedupe' => 'phase8-old-processed', ':payload' => "\x01\x02", ':status' => 'processed', ':received' => $old]);
    $event->execute([':dedupe' => 'phase8-old-failed', ':payload' => "\x03\x04", ':status' => 'failed', ':received' => $old]);
    $event->execute([':dedupe' => 'phase8-at-cutoff', ':payload' => "\x05\x06", ':status' => 'ignored', ':received' => $cutoff]);
    $event->execute([':dedupe' => 'phase8-old-queued', ':payload' => "\x07\x08", ':status' => 'queued', ':received' => $old]);

    $consent = $pdo->prepare(
        'INSERT INTO consent_log (owner_user_id, sms_number, remote_number, consent_status, source, consent_text, occurred_at, retained_until)
         VALUES (1, \'15557654321\', :remote, \'opted_in\', \'test fixture\', \'test-only consent text\', :occurred, :retained)'
    );
    $consent->execute([':remote' => '15551230001', ':occurred' => $old, ':retained' => $nowText]);
    $consent->execute([':remote' => '15551230002', ':occurred' => $old, ':retained' => $future]);
    $attempt = $pdo->prepare('INSERT INTO login_attempts (attempt_key, window_started_at, failures, locked_until, updated_at) VALUES (:key, :window, 1, 0, :updated)');
    $attempt->execute([':key' => 'phase8-old-login', ':window' => $now->getTimestamp() - 90 * 86400 - 1, ':updated' => $now->getTimestamp() - 90 * 86400 - 1]);
    $attempt->execute([':key' => 'phase8-current-login', ':window' => $now->getTimestamp(), ':updated' => $now->getTimestamp()]);
    $limit = $pdo->prepare('INSERT INTO api_rate_limits (bucket, next_slot_us, updated_at) VALUES (:bucket, 0, :updated)');
    $limit->execute([':bucket' => 'phase8-old-rate-limit', ':updated' => $old]);
    $limit->execute([':bucket' => 'phase8-current-rate-limit', ':updated' => $nowText]);

    $maintenance = new MaintenanceService($pdo);
    $preview = $maintenance->preview($now);
    $suite->same(2, $preview['webhook_payloads']);
    $suite->same(1, $preview['expired_consent_records']);
    $suite->same(1, $preview['old_login_attempts']);
    $suite->same(1, $preview['old_rate_limit_rows']);
    $pdo->exec("CREATE TRIGGER phase8_abort_consent_delete BEFORE DELETE ON consent_log BEGIN SELECT RAISE(ABORT, 'test-only rollback'); END");
    $suite->throws(static fn () => $maintenance->apply($now));
    $suite->same(2, (int) $pdo->query("SELECT length(payload_ciphertext) FROM webhook_events WHERE dedupe_key = 'phase8-old-processed'")->fetchColumn());
    $suite->same(2, (int) $pdo->query('SELECT COUNT(*) FROM consent_log')->fetchColumn());
    $pdo->exec('DROP TRIGGER phase8_abort_consent_delete');

    $applied = $maintenance->apply($now);
    $suite->same(2, $applied['webhook_payloads']);
    $suite->same(1, $applied['expired_consent_records']);
    $suite->same(1, $applied['old_login_attempts']);
    $suite->same(1, $applied['old_rate_limit_rows']);
    $purged = $pdo->query("SELECT payload_ciphertext, payload_purged_at FROM webhook_events WHERE dedupe_key = 'phase8-old-processed'")->fetch(PDO::FETCH_ASSOC);
    $suite->same(0, strlen((string) $purged['payload_ciphertext']));
    $suite->same($nowText, $purged['payload_purged_at']);
    $suite->same(1, (int) $pdo->query("SELECT COUNT(*) FROM webhook_events WHERE dedupe_key = 'phase8-old-processed'")->fetchColumn());
    $suite->same(2, (int) $pdo->query("SELECT length(payload_ciphertext) FROM webhook_events WHERE dedupe_key = 'phase8-at-cutoff'")->fetchColumn());
    $suite->same(2, (int) $pdo->query("SELECT length(payload_ciphertext) FROM webhook_events WHERE dedupe_key = 'phase8-old-queued'")->fetchColumn());
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM consent_log')->fetchColumn());
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn());
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM api_rate_limits')->fetchColumn());
    $suite->same(['webhook_payloads' => 0, 'expired_consent_records' => 0, 'old_login_attempts' => 0, 'old_rate_limit_rows' => 0], $maintenance->preview($now));

    $databasePath = Paths::path('data', 'phase8-secure-delete-' . bin2hex(random_bytes(6)) . '.sqlite');
    try {
        $filePdo = Connection::open($databasePath);
        $suite->same(1, (int) $filePdo->query('PRAGMA secure_delete')->fetchColumn());
        $suite->same(1, (int) $filePdo->query('PRAGMA foreign_keys')->fetchColumn());
        $filePdo = null;
    } finally {
        @unlink($databasePath);
        @unlink($databasePath . '-wal');
        @unlink($databasePath . '-shm');
    }
});

$suite->run('Phase 8 encrypted backups snapshot and verify data, reject tampering, and require a separate 32-byte key', function () use ($suite): void {
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'smsapp-phase8-backup-' . bin2hex(random_bytes(8));
    if (!mkdir($root, 0700, true)) {
        throw new RuntimeException('A private test directory could not be created.');
    }
    $removeTree = static function (string $path) use (&$removeTree): void {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $removeTree($path . DIRECTORY_SEPARATOR . $entry);
                }
            }
            @rmdir($path);
            return;
        }
        @unlink($path);
    };
    try {
        $databasePath = $root . DIRECTORY_SEPARATOR . 'app.sqlite';
        $settingsPath = $root . DIRECTORY_SEPARATOR . 'settings.enc';
        $masterKeyPath = $root . DIRECTORY_SEPARATOR . 'master.key';
        $backupDirectory = $root . DIRECTORY_SEPARATOR . 'backups';
        $pdo = new PDO('sqlite:' . $databasePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        (new Migrator())->migrate($pdo, dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations');
        $createdAt = gmdate('Y-m-d\TH:i:s\Z');
        $user = $pdo->prepare("INSERT INTO users (username, email, password_hash, role, status, timezone, created_at, updated_at)
            VALUES ('backup-test-owner', 'backup-test-owner@example.invalid', 'hash', 'user', 'active', 'UTC', :created, :updated)");
        $user->execute([':created' => $createdAt, ':updated' => $createdAt]);
        $appKey = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        file_put_contents($masterKeyPath, $appKey, LOCK_EX);
        $settingsJson = json_encode(SettingsRepository::defaults(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        file_put_contents($settingsPath, (new Crypto($appKey))->encrypt($settingsJson), LOCK_EX);
        $backupKey = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $backups = new EncryptedBackupService($pdo, $databasePath, $settingsPath, $masterKeyPath, $backupDirectory);
        $suite->throws(static fn () => $backups->create('short-key'));
        $created = $backups->create($backupKey);
        $suite->same(true, is_file($created['path']));
        $suite->true(str_ends_with($created['filename'], '.sbak'));
        $suite->true(!str_contains((string) file_get_contents($created['path']), 'SQLite format 3'));
        $verified = $backups->verify($created['path'], $backupKey);
        $suite->same('smsapp-backup-v1', $verified['format']);
        $suite->same('ok', $verified['database_integrity']);
        $suite->same(0, $verified['foreign_key_errors']);
        $suite->same(23, $verified['migrations']);
        $restoredDirectory = $root . DIRECTORY_SEPARATOR . 'restored';
        $restored = $backups->restoreTo($created['path'], $backupKey, $restoredDirectory);
        // restoreTo resolves the parent path; Windows may return different case,
        // slash style or a canonical temp path than sys_get_temp_dir().
        $expectedRestorePath = realpath($restoredDirectory);
        $actualRestorePath = realpath($restored['path']);
        $suite->true(is_string($expectedRestorePath) && is_string($actualRestorePath));
        $suite->same($expectedRestorePath, $actualRestorePath);
        $suite->same(23, $restored['migrations']);
        $suite->same(true, is_file($restoredDirectory . DIRECTORY_SEPARATOR . 'app.sqlite'));
        $suite->same(true, is_file($restoredDirectory . DIRECTORY_SEPARATOR . 'settings.enc'));
        $suite->same(true, is_file($restoredDirectory . DIRECTORY_SEPARATOR . 'master.key'));
        $restoredPdo = new PDO('sqlite:' . $restoredDirectory . DIRECTORY_SEPARATOR . 'app.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $suite->same('backup-test-owner', $restoredPdo->query('SELECT username FROM users LIMIT 1')->fetchColumn());
        $restoredCrypto = Crypto::load($restoredDirectory . DIRECTORY_SEPARATOR . 'master.key');
        $suite->same($settingsJson, $restoredCrypto->decrypt((string) file_get_contents($restoredDirectory . DIRECTORY_SEPARATOR . 'settings.enc')));
        $suite->throws(static fn () => $backups->restoreTo($created['path'], $backupKey, $restoredDirectory));
        $suite->throws(static fn () => $backups->verify($created['path'], random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));

        $encrypted = file_get_contents($created['path']);
        if (!is_string($encrypted)) {
            throw new RuntimeException('The test backup could not be read.');
        }
        $cipherOffset = strlen("SMSAPP-BACKUP-V1\n") + 4 + SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        $encrypted[$cipherOffset] = chr(ord($encrypted[$cipherOffset]) ^ 1);
        $corruptPath = $backupDirectory . DIRECTORY_SEPARATOR . 'corrupted-test.sbak';
        file_put_contents($corruptPath, $encrypted, LOCK_EX);
        $suite->throws(static fn () => $backups->verify($corruptPath, $backupKey));
        $suite->same([], array_values(array_filter(scandir($backupDirectory) ?: [], static fn (string $name): bool => str_starts_with($name, '.verify-'))));
    } finally {
        $restoredPdo = null;
        $backups = null;
        $pdo = null;
        $removeTree($root);
    }
});

$suite->run('delivery report drilldowns match account, status, period and paginate safely', function () use ($suite): void {
    $pdo = phase4Database();
    $other = insertPhase5Owner($pdo, 'reports-detail-other', 'reports-detail-other@example.invalid', 'bob', 'example.invalid', '15550002222');
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $old = gmdate('Y-m-d\TH:i:s\Z', time() - 100 * 86400);
    $scheduled = $pdo->prepare("INSERT INTO scheduled_messages (owner_user_id, sms_number, recipient_number, body, scheduled_at, timezone, status, attempts, last_error_code, created_at, updated_at, recipients_json)
        VALUES (:owner, '15557654321', '15551234567', 'PRIVATE BODY', :created, 'UTC', :status, 2, 'safe_test_code', :created, :updated, :recipients)");
    for ($i = 0; $i < 51; $i++) {
        $scheduled->execute([':owner' => 1, ':created' => $now, ':updated' => $now, ':status' => 'failed', ':recipients' => '["15551234567","15550001111"]']);
    }
    $scheduled->execute([':owner' => $other, ':created' => $now, ':updated' => $now, ':status' => 'failed', ':recipients' => '[]']);
    $scheduled->execute([':owner' => 1, ':created' => $old, ':updated' => $old, ':status' => 'failed', ':recipients' => '[]']);
    $scheduled->execute([':owner' => 1, ':created' => $now, ':updated' => $now, ':status' => 'sent', ':recipients' => '[]']);
    $campaign = $pdo->prepare("INSERT INTO campaigns (owner_user_id, name, sms_number, body, status, created_at, updated_at) VALUES (:owner, :name, '15557654321', 'PRIVATE BODY', 'queued', :now, :now2)");
    $recipient = $pdo->prepare("INSERT INTO campaign_recipients (campaign_id, recipient_number, status, created_at, updated_at) VALUES (:campaign, '15551234567', 'sent', :now, :now2)");
    foreach ([1, $other] as $owner) {
        $campaign->execute([':owner' => $owner, ':name' => $owner === 1 ? '<My campaign>' : 'Other owner', ':now' => $now, ':now2' => $now]);
        $recipient->execute([':campaign' => (int) $pdo->lastInsertId(), ':now' => $now, ':now2' => $now]);
    }
    $messageId = insertPhase5InboundMessage($pdo, 1, 'reports-detail-message', 'PRIVATE MESSAGE', '15551234567', '15557654321');
    $notifications = new NotificationService($pdo);
    $notifications->savePreferences(1, true);
    $suite->true($notifications->queueForInbound(1, $messageId));
    $pdo->exec("UPDATE smtp_notifications SET status = 'sent'");
    $service = new OperationsReportService($pdo);
    $page1 = $service->ownerDeliveryDetails(1, 30, 'scheduled', 'failed');
    $page2 = $service->ownerDeliveryDetails(1, 30, 'scheduled', 'failed', 2);
    $suite->same(50, count($page1['rows']));
    $suite->same(true, $page1['has_more']);
    $suite->same(1, count($page2['rows']));
    $suite->same(false, $page2['has_more']);
    $suite->same('15551234567, 15550001111', $page1['rows'][0]['recipient_display']);
    $suite->true(!array_key_exists('body', $page1['rows'][0]));
    $suite->same(1, count($service->ownerDeliveryDetails($other, 30, 'scheduled', 'failed')['rows']));
    $suite->same(1, count($service->ownerDeliveryDetails(1, 30, 'campaign_recipients', 'sent')['rows']));
    $suite->same('<My campaign>', $service->ownerDeliveryDetails(1, 30, 'campaign_recipients', 'sent')['rows'][0]['campaign_name']);
    $suite->same(1, count($service->ownerDeliveryDetails(1, 30, 'email_notifications', 'sent')['rows']));
    $suite->same(0, count($service->ownerDeliveryDetails($other, 30, 'email_notifications', 'sent')['rows']));
    $suite->throws(static fn () => $service->ownerDeliveryDetails(1, 30, 'scheduled; DROP TABLE users', 'failed'));
    $suite->throws(static fn () => $service->ownerDeliveryDetails(1, 30, 'scheduled', "failed' OR 1=1 --"));
    $report = $service->ownerReport(1, 30);
    $failed = array_values(array_filter($report['deliveries']['scheduled'], static fn (array $row): bool => $row['status'] === 'failed'));
    $suite->same(51, (int) $failed[0]['total']);

    $savedSession = $_SESSION;
    $_SESSION['user_id'] = 1; $_SESSION['auth_version'] = 1; $_SESSION['last_activity'] = time();
    try {
        $controller = new OperationsController($service, new Auth($pdo, new Csrf()), new View(dirname(__DIR__) . '/app/views'), 'Test');
        $response = $controller->ownerReports(new Request('GET', '/app/reports', ['days' => '30', 'type' => 'campaign_recipients', 'status' => 'sent'], [], [], '127.0.0.1', 'test'));
        $suite->true(str_contains($response->body, 'reports-count-link'));
        $suite->true(str_contains($response->body, 'id="delivery-details"'));
        $suite->true(str_contains($response->body, '&lt;My campaign&gt;'));
        $suite->true(!str_contains($response->body, 'PRIVATE BODY'));
        $suite->true(!str_contains($response->body, 'Other owner'));
        $suite->throws(static fn () => $controller->ownerReports(new Request('GET', '/app/reports', ['type' => ['scheduled'], 'status' => 'sent'], [], [], '127.0.0.1', 'test')));
    } finally { $_SESSION = $savedSession; }
});

$suite->run('report timestamps use the user timezone and twelve-hour time', function () use ($suite): void {
    $render = static function (string $timezone, string $status = 'queued'): string {
        $currentUser = ['timezone' => $timezone];
        $report = ['days' => 7, 'start' => '2024-03-10T00:00:00Z', 'end' => '2024-03-11T00:00:00Z'];
        $deliveryDetail = ['type' => 'scheduled', 'status' => $status, 'page' => 1, 'rows' => [[
            'id' => 1, 'status' => $status, 'campaign_name' => '', 'sms_number' => '', 'recipient_display' => '', 'message_type' => '',
            'created_at' => '2024-03-10T06:30:00Z', 'updated_at' => '2024-03-10T07:30:00Z',
            'sent_at' => '2024-03-10T16:00:00Z', 'due_at' => '2024-03-11T04:00:00Z', 'attempts' => 1, 'last_error_code' => '',
        ]]];
        ob_start();
        require dirname(__DIR__) . '/app/views/reports.php';
        return (string) ob_get_clean();
    };
    $newYork = $render('America/New_York');
    $suite->true(str_contains($newYork, 'Mar 10, 2024 · 1:30 AM'));
    $suite->true(str_contains($newYork, 'Mar 10, 2024 · 3:30 AM'));
    $suite->true(str_contains($newYork, 'Mar 10, 2024 · 12:00 PM'));
    $suite->true(str_contains($newYork, 'Mar 11, 2024 · 12:00 AM'));
    $suite->true(str_contains($newYork, 'Times shown in America/New_York'));
    $suite->true(str_contains($newYork, 'UTC calendar-day window; end time is exclusive'));
    $manila = $render('Asia/Manila');
    $suite->true(str_contains($manila, 'Mar 10, 2024 · 2:30 PM'));
    $suite->true(str_contains($render('invalid/timezone'), 'Mar 10, 2024 · 6:30 AM'));
    $suite->true(str_contains($render('invalid/timezone'), 'Times shown in UTC'));
});

$suite->run('account creation identifies username, email and provider identity conflicts', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("UPDATE users SET role = 'super_admin' WHERE id = 1");
    $oldSession = $_SESSION;
    $_SESSION = ['user_id' => 1, 'auth_version' => 1, 'last_activity' => time()];
    try {
        $controller = new UserAdminController($pdo, new Auth($pdo, new Csrf()), new PasswordHasher(), new View(dirname(__DIR__) . '/app/views'), 'Test');
        $base = ['username' => 'new-user', 'email' => 'new-user@example.invalid', 'role' => 'user', 'timezone' => 'UTC', 'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password', 'ns_user' => 'new-ns-user', 'ns_domain' => 'example.invalid'];
        $submit = static fn (array $form): Response => $controller->create(new Request('POST', '/admin/users', [], $form, [], '', ''));
        $name = $submit(array_replace($base, ['username' => 'OUTBOUND-OWNER']));
        $suite->same(409, $name->status);
        $suite->true(str_contains($name->body, 'That username is already in use'));
        $suite->true(!str_contains($name->body, 'That email address is already in use'));
        $email = $submit(array_replace($base, ['email' => 'OUTBOUND-OWNER@EXAMPLE.INVALID']));
        $suite->true(str_contains($email->body, 'That email address is already in use'));
        $identity = $submit(array_replace($base, ['ns_user' => 'alice']));
        $suite->true(str_contains($identity->body, 'NetSapiens user and domain are already linked'));
        $suite->true(str_contains($identity->body, 'Sharing one NetSapiens identity is not yet supported'));
        $suite->true(!str_contains($identity->body, 'a-strong-password'));
        $suite->true(str_contains($identity->body, 'value="new-user"'));
        $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
    } finally { $_SESSION = $oldSession; }
});

$suite->run('shared-number permission foundation requires active assigned matching identity', function () use ($suite): void {
    // Isolated proposed multi-user identity fixture; production schema still blocks duplicate links.
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, status TEXT NOT NULL);
        CREATE TABLE user_ns_links (user_id INTEGER PRIMARY KEY, ns_user TEXT NOT NULL, ns_domain TEXT NOT NULL);
        CREATE TABLE sms_numbers (id INTEGER PRIMARY KEY, ns_number TEXT NOT NULL, owner_ns_user TEXT NOT NULL, ns_domain TEXT NOT NULL, active INTEGER NOT NULL);
        CREATE TABLE user_numbers (user_id INTEGER NOT NULL, sms_number_id INTEGER NOT NULL, PRIMARY KEY(user_id, sms_number_id));
        INSERT INTO users VALUES (1, 'active'), (2, 'active'), (3, 'active'), (4, 'disabled');
        INSERT INTO user_ns_links VALUES (1,'alice','example.invalid'), (2,'alice','example.invalid'), (3,'bob','example.invalid'), (4,'alice','example.invalid');
        INSERT INTO sms_numbers VALUES (1,'15557654321','alice','example.invalid',1), (2,'15550003333','alice','example.invalid',0);
        INSERT INTO user_numbers VALUES (1,1), (2,1), (2,2), (3,1), (4,1)");
    $access = new SenderAccess($pdo);
    $suite->true($access->canAccessNumber(1, '15557654321', true));
    $suite->true($access->canAccessNumber(2, '15557654321', true));
    $suite->same(false, $access->canAccessNumber(3, '15557654321'));
    $suite->same(false, $access->canAccessNumber(4, '15557654321'));
    $suite->same(false, $access->canAccessNumber(1, '15550003333'));
    $suite->true($access->canAccessNumber(2, '15550003333'));
    $suite->same(false, $access->canAccessNumber(2, '15550003333', true));
    $suite->same(false, $access->canAccessNumber(2, "15557654321' OR 1=1 --"));
    $pdo->exec('DELETE FROM user_numbers WHERE user_id = 2 AND sms_number_id = 1');
    $suite->same(false, $access->canAccessNumber(2, '15557654321'));
    $suite->true($access->canAccessNumber(1, '15557654321'));
});

$suite->run('future shared number assignments enforce identity and isolate revocation', function () use ($suite): void {
    // Models the future many-user identity; the production link constraint remains unchanged.
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec("PRAGMA foreign_keys = ON;
        CREATE TABLE users (id INTEGER PRIMARY KEY, status TEXT NOT NULL);
        CREATE TABLE user_ns_links (user_id INTEGER PRIMARY KEY, ns_user TEXT NOT NULL, ns_domain TEXT NOT NULL);
        CREATE TABLE provider_identities (id INTEGER PRIMARY KEY, ns_user TEXT NOT NULL, ns_domain TEXT NOT NULL);
        CREATE TABLE provider_identity_memberships (user_id INTEGER PRIMARY KEY, identity_id INTEGER NOT NULL REFERENCES provider_identities(id));
        CREATE TABLE sms_numbers (id INTEGER PRIMARY KEY, owner_ns_user TEXT NOT NULL, ns_domain TEXT NOT NULL);
        CREATE TABLE user_numbers (user_id INTEGER NOT NULL REFERENCES users(id), sms_number_id INTEGER NOT NULL REFERENCES sms_numbers(id), assigned_by INTEGER REFERENCES users(id), assigned_at TEXT NOT NULL, PRIMARY KEY(user_id,sms_number_id));
        INSERT INTO users VALUES (1,'active'),(2,'active'),(3,'active'),(4,'disabled'),(5,'active');
        INSERT INTO user_ns_links VALUES (1,'alice','example.invalid'),(2,'alice','example.invalid'),(3,'bob','example.invalid'),(4,'alice','example.invalid'),(5,'alice','other.invalid');
        INSERT INTO provider_identities VALUES (1,'alice','example.invalid'),(2,'bob','example.invalid'),(3,'alice','other.invalid');
        INSERT INTO provider_identity_memberships VALUES (1,1),(2,1),(3,2),(4,1),(5,3);
        INSERT INTO sms_numbers VALUES (1,'alice','example.invalid'),(2,'alice','other.invalid');");
    $service = new \SmsApp\Administration\SharedNumberAssignments($pdo);
    $suite->throws(static fn () => $service->assign(1, 1, 1, 'now'));
    $suite->throws(static fn () => $service->revoke(1, 1));
    $pdo->beginTransaction();
    $suite->true($service->assign(1, 1, 1, 'first'));
    $suite->true($service->assign(2, 1, 1, 'second'));
    $suite->same(false, $service->assign(2, 1, 1, 'later'));
    $suite->same('second', $pdo->query('SELECT assigned_at FROM user_numbers WHERE user_id = 2 AND sms_number_id = 1')->fetchColumn());
    // Disabled accounts may retain assignments, but SenderAccess denies their use.
    $suite->true($service->assign(4, 1, 1, 'now'));
    foreach ([3,5,999] as $userId) $suite->throws(static fn () => $service->assign($userId, 1, 1, 'now'));
    $suite->throws(static fn () => $service->assign(1, 999, 1, 'now'));
    $pdo->exec('UPDATE provider_identity_memberships SET identity_id = 2 WHERE user_id = 2');
    $suite->throws(static fn () => $service->assign(2, 2, 1, 'now'));
    $suite->throws(static fn () => $service->assign(2, 1, 1, 'now'));
    $pdo->exec('UPDATE provider_identity_memberships SET identity_id = 1 WHERE user_id = 2');
    $suite->true($service->revoke(2, 1));
    $suite->same(false, $service->revoke(2, 1));
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE user_id = 1 AND sms_number_id = 1')->fetchColumn());
    $pdo->rollBack();
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('multi identity sender authorization requires both membership and number assignment', function () use ($suite): void {
    // Additional memberships are fixture-only; production still enforces the legacy link restriction.
    $pdo = phase4Database();
    $other = insertPhase5Owner($pdo, 'multi-owner', 'multi-owner@example.invalid', 'bob', 'second.invalid', '15550002222');
    $sender = new \SmsApp\Messaging\MultiIdentitySenderAccess($pdo);
    $suite->same(['15557654321'], array_column($sender->assignedNumbers(1), 'ns_number'));
    $pdo->exec("INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at)
        SELECT 1,id,'now','now' FROM provider_identities WHERE ns_user='bob' AND ns_domain='second.invalid'");
    $suite->same(['15557654321'], array_column($sender->assignedNumbers(1), 'ns_number')); // membership alone is insufficient
    $pdo->exec("INSERT INTO user_numbers (user_id,sms_number_id,assigned_at)
        SELECT 1,id,'now' FROM sms_numbers WHERE ns_number='15550002222'");
    $rows = $sender->assignedNumbers(1);
    $byNumber = [];
    foreach ($rows as $row) $byNumber[$row['ns_number']] = $row['owner_ns_user'] . '@' . $row['ns_domain'];
    ksort($byNumber);
    $suite->same(['15550002222'=>'bob@second.invalid','15557654321'=>'alice@example.invalid'], $byNumber);
    $pdo->exec("UPDATE sms_numbers SET active=0 WHERE ns_number='15550002222'");
    $suite->same(['15557654321'], array_column($sender->assignedNumbers(1), 'ns_number'));
    $suite->same(2, count($sender->assignedNumbers(1, false)));
    $pdo->exec("UPDATE sms_numbers SET active=1 WHERE ns_number='15550002222'");
    $pdo->exec("DELETE FROM provider_identity_memberships WHERE user_id=1 AND identity_id=(SELECT id FROM provider_identities WHERE ns_user='bob')");
    $suite->same(['15557654321'], array_column($sender->assignedNumbers(1), 'ns_number')); // stale assignment cannot grant access
    $suite->same(['15550002222'], array_column($sender->assignedNumbers($other), 'ns_number'));
    $pdo->exec("UPDATE users SET status='disabled' WHERE id=1");
    $suite->same([], $sender->assignedNumbers(1));
    $suite->same([], $sender->assignedNumbers(1, false));
    $suite->same(['15550002222'], array_column($sender->assignedNumbers($other), 'ns_number'));
});

$suite->run('legacy shared access impact is aggregate read-only and excludes deleted records', function () use ($suite): void {
    $pdo = phase4Database();
    insertPhase5InboundMessage($pdo, 1, 'impact-allowed', 'private text', '15551234567', '15557654321');
    insertPhase5InboundMessage($pdo, 1, 'impact-blocked', 'private text', '15551234567', '');
    insertPhase5InboundMessage($pdo, 1, 'impact-hidden', 'private text', '15551234567', '15557654321');
    $pdo->exec("UPDATE sessions_cache SET local_deleted_at='2026-01-01' WHERE session_id='phase5-session-impact-hidden'");
    $pdo->exec("INSERT INTO messages (owner_user_id,session_id,ns_message_id,direction,occurred_at,created_at,updated_at,deleted_at)
        VALUES (1,'phase5-session-impact-blocked','impact-deleted','inbound','now','now','now','now')");
    $pdo->exec('PRAGMA query_only=ON');
    $pdo->beginTransaction();
    $result = (new \SmsApp\Messaging\SharedAccessImpact($pdo))->inspect();
    $pdo->commit();
    $suite->same(2, $result['visible_sessions']);
    $suite->same(2, $result['visible_messages']);
    $suite->same(1, $result['prototype_allowed_sessions']);
    $suite->same(1, $result['prototype_blocked_sessions']);
    $suite->same(1, $result['prototype_blocked_messages']);
    $suite->same(1, $result['prototype_blocked_active_owner_sessions']);
    $pdo->exec('PRAGMA query_only=OFF');
    $pdo->exec("UPDATE users SET status='disabled' WHERE id=1");
    $result = (new \SmsApp\Messaging\SharedAccessImpact($pdo))->inspect();
    $suite->same(0, $result['prototype_allowed_sessions']);
    $suite->same(2, $result['prototype_blocked_inactive_or_missing_owner_sessions']);
});

$suite->run('shared conversation access requires matching identity and explicit assigned local number', function () use ($suite): void {
    // This fixture permits duplicate links; production does not enable them yet.
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, status TEXT);
        CREATE TABLE user_ns_links (user_id INTEGER PRIMARY KEY, ns_user TEXT, ns_domain TEXT);
        CREATE TABLE provider_identities (id INTEGER PRIMARY KEY, ns_user TEXT, ns_domain TEXT);
        CREATE TABLE provider_identity_memberships (user_id INTEGER, identity_id INTEGER, PRIMARY KEY(user_id,identity_id));
        CREATE TABLE sms_numbers (id INTEGER PRIMARY KEY, ns_number TEXT, owner_ns_user TEXT, ns_domain TEXT);
        CREATE TABLE user_numbers (user_id INTEGER, sms_number_id INTEGER, PRIMARY KEY(user_id,sms_number_id));
        CREATE TABLE sessions_cache (owner_user_id INTEGER, session_id TEXT, ns_domain TEXT, smsani TEXT, PRIMARY KEY(owner_user_id,session_id));
        INSERT INTO users VALUES (1,'active'), (2,'active'), (3,'active'), (4,'disabled');
        INSERT INTO user_ns_links VALUES (1,'alice','example.invalid'),(2,'alice','example.invalid'),(3,'bob','example.invalid'),(4,'alice','example.invalid');
        INSERT INTO provider_identities VALUES (1,'alice','example.invalid'),(2,'bob','example.invalid');
        INSERT INTO provider_identity_memberships VALUES (1,1),(2,1),(3,2),(4,1);
        INSERT INTO sms_numbers VALUES (1,'15557654321','alice','example.invalid'),(2,'15550003333','alice','example.invalid'),(3,'15550004444','bob','example.invalid');
        INSERT INTO user_numbers VALUES (1,1),(1,2),(2,1),(3,1),(4,1);
        INSERT INTO sessions_cache VALUES (1,'shared','example.invalid','+1 (555) 765-4321'),(1,'private','example.invalid','15550003333'),(1,'unknown','example.invalid',''),(1,'wrong-domain','other.invalid','15557654321'),(3,'bob-session','example.invalid','15550004444');");
    $access = new \SmsApp\Messaging\SharedConversationAccess($pdo);
    $suite->same(['owner_user_id'=>1, 'sms_number_id'=>1], $access->resolve(1,1,'shared'));
    $suite->same(['owner_user_id'=>1, 'sms_number_id'=>1], $access->resolve(2,1,'shared'));
    $suite->same(null, $access->resolve(2,1,'private'));
    $suite->same(null, $access->resolve(3,1,'shared'));
    $suite->same(null, $access->resolve(4,1,'shared'));
    $suite->same(null, $access->resolve(2,1,'unknown'));
    $suite->same(null, $access->resolve(2,1,'wrong-domain'));
    $suite->same(null, $access->resolve(2,1,"shared' OR 1=1 --"));
    $pdo->exec('INSERT INTO provider_identity_memberships VALUES (2,2)');
    $suite->same(null, $access->resolve(2,3,'bob-session')); // membership alone does not assign a number
    $pdo->exec('INSERT INTO user_numbers VALUES (2,3)');
    $suite->same(['owner_user_id'=>3, 'sms_number_id'=>3], $access->resolve(2,3,'bob-session'));
    $suite->same(['owner_user_id'=>1, 'sms_number_id'=>1], $access->resolve(2,1,'shared')); // one user, two identities
    $pdo->exec('DELETE FROM provider_identity_memberships WHERE user_id=2 AND identity_id=2');
    $suite->same(null, $access->resolve(2,3,'bob-session'));
    $suite->same(['owner_user_id'=>1, 'sms_number_id'=>1], $access->resolve(2,1,'shared'));
    $pdo->exec("UPDATE users SET status='disabled' WHERE id=1");
    $suite->same(['owner_user_id'=>1, 'sms_number_id'=>1], $access->resolve(2,1,'shared')); // owner deactivation must not orphan shared data
    $pdo->exec("INSERT INTO sms_numbers VALUES (4,'5557654321','alice','example.invalid')");
    $suite->same(null, $access->resolve(2,1,'shared')); // ambiguous even when only one equivalent is assigned
    $pdo->exec('DELETE FROM sms_numbers WHERE id=4');
    $pdo->exec('DELETE FROM user_numbers WHERE user_id=2 AND sms_number_id=1');
    $suite->same(null, $access->resolve(2,1,'shared'));
});

$suite->run('shared history storage upgrade leaves legacy history and folder state untouched', function () use ($suite): void {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys=ON');
    $pdo->exec('CREATE TABLE schema_migrations (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
    $files = glob(dirname(__DIR__) . '/database/migrations/*.sql') ?: []; sort($files, SORT_STRING);
    foreach (array_slice($files, 0, 17) as $file) {
        $pdo->exec((string) file_get_contents($file));
        $pdo->prepare("INSERT INTO schema_migrations (version,applied_at) VALUES (:version,'now')")->execute([':version'=>basename($file)]);
    }
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES ('upgrade-owner','upgrade@example.invalid','hash','user','active','now','now');
        INSERT INTO user_ns_links (user_id,ns_user,ns_domain,timezone,created_at,updated_at) VALUES (1,'alice','example.invalid','UTC','now','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES ('15557654321','example.invalid','alice','',1,'now','now');
        INSERT INTO sessions_cache (owner_user_id,ns_domain,session_id,smsani,local_read_status,created_at,updated_at) VALUES (1,'example.invalid','kept','15557654321','unread','now','now');
        INSERT INTO messages (owner_user_id,session_id,ns_message_id,direction,text,occurred_at,created_at,updated_at) VALUES (1,'kept','kept-message','inbound','kept text','now','now','now');
        INSERT INTO folders (owner_user_id,name,folder_key,is_system,created_at,updated_at) VALUES (1,'Spam','spam',1,'now','now');
        INSERT INTO session_folder (owner_user_id,session_id,folder_id,updated_at) VALUES (1,'kept',1,'now')");
    $session = $pdo->query('SELECT * FROM sessions_cache')->fetch(PDO::FETCH_ASSOC);
    $message = $pdo->query('SELECT * FROM messages')->fetch(PDO::FETCH_ASSOC);
    $folder = $pdo->query('SELECT * FROM session_folder')->fetch(PDO::FETCH_ASSOC);
    (new Migrator())->migrate($pdo, dirname(__DIR__) . '/database/migrations');
    $suite->same($session, $pdo->query('SELECT * FROM sessions_cache')->fetch(PDO::FETCH_ASSOC));
    $suite->same($message, $pdo->query('SELECT * FROM messages')->fetch(PDO::FETCH_ASSOC));
    $suite->same($folder, $pdo->query('SELECT * FROM session_folder')->fetch(PDO::FETCH_ASSOC));
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shared_conversations')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shared_messages')->fetchColumn());
    $suite->same(23, (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared history ownership guards block unsafe number transfers and identity changes', function () use ($suite): void {
    $pdo = phase4Database();
    $identity = (int) $pdo->query("SELECT id FROM provider_identities WHERE ns_user='alice'")->fetchColumn();
    $pdo->exec("INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES ('15550009999','example.invalid','alice','unused',1,'now','now');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,created_at,updated_at) VALUES ($identity,1,'guard-session','example.invalid','now','now');
        INSERT INTO shared_messages (conversation_id,ns_message_id,direction,occurred_at,created_at,updated_at) VALUES (1,'guard-message','inbound','now','now','now')");
    $suite->throws(static fn () => $pdo->exec("UPDATE sms_numbers SET owner_ns_user='bob' WHERE id=1"));
    $suite->throws(static fn () => $pdo->exec("UPDATE sms_numbers SET ns_domain='other.invalid' WHERE id=1"));
    $suite->throws(static fn () => $pdo->exec("UPDATE sms_numbers SET ns_number='15550000000' WHERE id=1"));
    $suite->throws(static fn () => $pdo->exec('DELETE FROM sms_numbers WHERE id=1'));
    $suite->throws(static fn () => $pdo->exec("UPDATE provider_identities SET ns_user='bob' WHERE id=$identity"));
    $suite->throws(static fn () => $pdo->exec("UPDATE provider_identities SET ns_domain='other.invalid' WHERE id=$identity"));
    $suite->throws(static fn () => $pdo->exec("DELETE FROM provider_identities WHERE id=$identity"));
    $pdo->exec("UPDATE sms_numbers SET label='updated',active=0,ns_number=ns_number WHERE id=1;
        UPDATE provider_identities SET ns_user=ns_user WHERE id=$identity;
        UPDATE sms_numbers SET owner_ns_user='bob' WHERE id=2;
        DELETE FROM user_numbers WHERE user_id=1 AND sms_number_id=1");
    $suite->same('updated', $pdo->query('SELECT label FROM sms_numbers WHERE id=1')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE user_id=1 AND sms_number_id=1')->fetchColumn());
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM shared_messages')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('ownership guard migration refuses preexisting inconsistent shared rows atomically', function () use ($suite): void {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys=ON');
    $pdo->exec('CREATE TABLE schema_migrations (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
    $files = glob(dirname(__DIR__) . '/database/migrations/*.sql') ?: []; sort($files, SORT_STRING);
    foreach (array_slice($files,0,19) as $file) {
        $pdo->exec((string) file_get_contents($file));
        $pdo->prepare("INSERT INTO schema_migrations (version,applied_at) VALUES (:version,'now')")->execute([':version'=>basename($file)]);
    }
    $pdo->exec("INSERT INTO provider_identities (ns_user,ns_domain,created_at) VALUES ('alice','example.invalid','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES ('15557654321','example.invalid','alice','',1,'now','now');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,created_at,updated_at) VALUES (1,1,'pre-guard','example.invalid','now','now');
        UPDATE sms_numbers SET owner_ns_user='wrong' WHERE id=1");
    $migrator = new Migrator();
    $suite->throws(static fn () => $migrator->migrate($pdo, dirname(__DIR__) . '/database/migrations'));
    $suite->same(19, (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn());
    $suite->same(0, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='trigger' AND name='shared_history_number_ownership_update'")->fetchColumn());
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM shared_conversations')->fetchColumn());
    $pdo->exec("UPDATE sms_numbers SET owner_ns_user='alice' WHERE id=1");
    $migrator->migrate($pdo, dirname(__DIR__) . '/database/migrations');
    $suite->same(23, (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn());
    $suite->throws(static fn () => $pdo->exec("UPDATE sms_numbers SET owner_ns_user='wrong' WHERE id=1"));
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('dormant shared history storage is owner-independent and rejects identity or provider ID collisions', function () use ($suite): void {
    $pdo = phase4Database();
    $legacyMessage = insertPhase5InboundMessage($pdo, 1, 'legacy-history', 'legacy stays', '15550002222', '15557654321');
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shared_conversations')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shared_messages')->fetchColumn());
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES ('other-history','other-history@example.invalid','hash','user','active','now','now');
        INSERT INTO user_ns_links (user_id,ns_user,ns_domain,timezone,created_at,updated_at) VALUES (2,'bob','other.invalid','UTC','now','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES ('15550002222','other.invalid','bob','',1,'now','now')");
    $identity = (int) $pdo->query("SELECT id FROM provider_identities WHERE ns_user='alice'")->fetchColumn();
    $otherIdentity = (int) $pdo->query("SELECT id FROM provider_identities WHERE ns_user='bob'")->fetchColumn();
    $suite->throws(static fn () => $pdo->exec("INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,created_at,updated_at) VALUES ($identity,2,'wrong-number','example.invalid','now','now')"));
    $suite->throws(static fn () => $pdo->exec("INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,created_at,updated_at) VALUES ($identity,1,'wrong-domain','other.invalid','now','now')"));
    $pdo->exec("INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,legacy_session_row_id,ns_domain,smsani,local_read_status,local_deleted_at,remote_deleted_at,folder_key,created_at,updated_at)
        VALUES ($identity,1,'fixture-session',1,'example.invalid','15557654321','unread','local','remote','spam','now','now');
        INSERT INTO shared_messages (conversation_id,legacy_message_id,ns_message_id,direction,text,occurred_at,deleted_at,created_at,updated_at)
        VALUES (1,$legacyMessage,'fixture-message','inbound','private history','now','deleted','now','now')");
    $suite->throws(static fn () => $pdo->exec("INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,created_at,updated_at) VALUES ($identity,1,'fixture-session','example.invalid','now','now')"));
    $suite->throws(static fn () => $pdo->exec("UPDATE shared_conversations SET sms_number_id=2 WHERE id=1"));
    $pdo->exec("INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,created_at,updated_at) VALUES ($otherIdentity,2,'fixture-session','other.invalid','now','now')");
    $suite->throws(static fn () => $pdo->exec("INSERT INTO shared_messages (conversation_id,ns_message_id,direction,occurred_at,created_at,updated_at) VALUES (2,'fixture-message','inbound','now','now','now')"));
    $suite->same('legacy stays', $pdo->query("SELECT text FROM messages WHERE ns_message_id='legacy-history'")->fetchColumn());
    $pdo->exec('DELETE FROM users WHERE id=1');
    $suite->same('private history', $pdo->query("SELECT text FROM shared_messages WHERE ns_message_id='fixture-message'")->fetchColumn());
    $suite->same('unread', $pdo->query('SELECT local_read_status FROM shared_conversations WHERE id=1')->fetchColumn());
    $suite->same('spam', $pdo->query('SELECT folder_key FROM shared_conversations WHERE id=1')->fetchColumn());
    $suite->same('deleted', $pdo->query("SELECT deleted_at FROM shared_messages WHERE ns_message_id='fixture-message'")->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared sync readiness counts legacy writer incompatibilities without writes', function () use ($suite): void {
    $pdo = phase4Database();
    insertPhase5InboundMessage($pdo, 1, 'check-one', 'private one', '15550002222', '15557654321', 'example.invalid', '2026-01-02T00:00:00Z');
    $pdo->exec("UPDATE sessions_cache SET last_timestamp='2026-01-02T00:00:00Z' WHERE session_id='phase5-session-check-one';
        UPDATE messages SET status_updated_at='2026-01-03T00:00:00Z' WHERE ns_message_id='check-one';
        INSERT INTO messages (owner_user_id,session_id,ns_message_id,direction,type,status,status_raw,text,from_num,to_num,occurred_at,status_updated_at,created_at,updated_at)
        VALUES (1,'phase5-session-check-one','check-two','inbound','mms','INVALID','x','private two','bad','15550009999','2026-01-02T00:00:00Z',NULL,'now','now');
        INSERT INTO messages (owner_user_id,session_id,ns_message_id,direction,type,status,status_raw,text,from_num,to_num,occurred_at,status_updated_at,created_at,updated_at)
        VALUES (1,'phase5-session-check-one','check-three','outbound','sms','sent','','private three','+1 (555) 765-4321','15550002222','2026-01-04 00:00:00','invalid','now','now');");
    insertPhase5InboundMessage($pdo, 1, 'check-other', 'private four', '15550002222', '15557654321', 'example.invalid', '2026-01-02T00:00:00Z');
    $pdo->exec("UPDATE sessions_cache SET last_timestamp='bad' WHERE session_id='phase5-session-check-other'; UPDATE messages SET text=replace(hex(zeroblob(20001)),'00','a') WHERE ns_message_id='check-three'");
    $before = $pdo->query('SELECT total_changes()')->fetchColumn();
    $pdo->exec('PRAGMA query_only=ON'); $pdo->beginTransaction();
    $counts = (new SharedSyncReadiness($pdo))->inspect(); $pdo->commit();
    $suite->same(2, $counts['source_sessions']); $suite->same(4, $counts['source_messages']);
    $suite->same(1, $counts['invalid_session_timestamps']); $suite->same(0, $counts['missing_sessions']);
    $suite->same(1, $counts['unsupported_message_types']); $suite->same(0, $counts['invalid_message_ids']);
    $suite->same(1, $counts['invalid_message_timestamps']); $suite->same(2, $counts['missing_status_timestamps']);
    $suite->same(1, $counts['invalid_status_timestamps']); $suite->same(1, $counts['invalid_statuses']);
    $suite->same(1, $counts['invalid_addresses']); $suite->same(1, $counts['local_number_mismatches']);
    $suite->same(1, $counts['oversized_message_texts']); $suite->same(1, $counts['tied_timestamp_groups']);
    $suite->same(2, $counts['messages_in_tied_timestamp_groups']);
    $suite->same(1, $counts['session_time_shape_utc_seconds']); $suite->same(1, $counts['session_time_shape_other']);
    $suite->same(3, $counts['message_time_shape_utc_seconds']); $suite->same(1, $counts['message_time_shape_naive_seconds']);
    $suite->same(3, $counts['type_sms_case_insensitive']); $suite->same(1, $counts['type_mms_case_insensitive']);
    $suite->same(3, $counts['from_phone']); $suite->same(1, $counts['from_non_phone']);
    $suite->same(4, $counts['to_phone']); $suite->same(3, $counts['local_both_valid_equal']);
    $suite->same(1, $counts['local_both_valid_different']); $suite->same(0, $counts['message_local_unusable']);
    $suite->same($before, $pdo->query('SELECT total_changes()')->fetchColumn());
    $suite->true(!str_contains(json_encode($counts, JSON_THROW_ON_ERROR), 'private'));
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared sync readiness reports timestamp shapes without assuming validity or timezone', function () use ($suite): void {
    $pdo = phase4Database();
    $session = $pdo->prepare("INSERT INTO sessions_cache (owner_user_id,ns_domain,session_id,smsani,last_timestamp,created_at,updated_at) VALUES (1,'example.invalid',:session,'15557654321',:ts,'now','now')");
    $message = $pdo->prepare("INSERT INTO messages (owner_user_id,session_id,ns_message_id,direction,from_num,to_num,occurred_at,created_at,updated_at) VALUES (1,:session,:message,'inbound','','15557654321',:ts,'now','now')");
    $times = [null,'2026-99-02T00:00:00Z','2026-01-02 00:00:00','2026-01-02T00:00:00+08:00',
        '2026-01-02T00:00:00.123Z','1767312000','unrecognized'];
    foreach ($times as $index=>$time) {
        $session->execute([':session'=>'shape-' . $index, ':ts'=>$time]);
        $message->execute([':session'=>'shape-' . $index, ':message'=>'shape-message-' . $index, ':ts'=>$time ?? '']);
    }
    $pdo->exec('PRAGMA query_only=ON');
    $counts = (new SharedSyncReadiness($pdo))->inspect();
    foreach (['missing','utc_seconds','naive_seconds','offset_seconds','fractional_iso','epoch_digits','other'] as $shape) {
        $suite->same(1, $counts['session_time_shape_' . $shape]);
        $suite->same(1, $counts['message_time_shape_' . $shape]);
    }
    $suite->same(6, $counts['invalid_session_timestamps']);
    $suite->same(7, $counts['invalid_message_timestamps']);
    $suite->same(7, $counts['from_empty']); $suite->same(7, $counts['local_both_valid_equal']);
    $suite->same(0, $counts['tied_timestamp_groups']);
});

$suite->run('legacy reconciliation preserves provider fields and does not prove their semantics', function () use ($suite): void {
    $pdo = phase4Database();
    $processor = new WebhookEventProcessor($pdo, new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $link = ['ns_user'=>'alice', 'ns_domain'=>'example.invalid'];
    $base = ['messagesession-id'=>'evidence-session', 'messagesession-sms-number'=>'15557654321',
        'timestamp'=>'2026-01-02 03:04:05', 'type'=>'sms', 'status'=>'sent'];
    $apply = static fn (array $payload, string $received): bool => $processor->applyReconciledMessage(1, $link, $payload, $received);
    $suite->true($apply($base + ['id'=>'evidence-in', 'direction'=>'term', 'from-number'=>'15557654321', 'terminating-number'=>'15550002222'], '2026-01-02T04:00:00Z'));
    $suite->true($apply($base + ['id'=>'evidence-out', 'direction'=>'orig', 'from-number'=>'15550002222'], '2026-01-02T04:00:00Z'));
    $suite->true($apply($base + ['id'=>'evidence-fallback', 'from-user-id'=>'alice'], '2026-01-02T04:00:00Z'));
    $suite->true($apply($base + ['id'=>'evidence-unspecified'], '2026-01-02T04:00:00Z'));
    $get = $pdo->prepare('SELECT direction,from_num,to_num,occurred_at,status,status_updated_at,source FROM messages WHERE ns_message_id=:id');
    $row = static function (string $id) use ($get): array { $get->execute([':id'=>$id]); return $get->fetch(); };
    $suite->same(['direction'=>'inbound','from_num'=>'15557654321','to_num'=>'15550002222','occurred_at'=>'2026-01-02 03:04:05','status'=>'sent','status_updated_at'=>'2026-01-02T04:00:00Z','source'=>'reconcile'], $row('evidence-in'));
    $suite->same('outbound', $row('evidence-out')['direction']);
    $suite->same('15550002222', $row('evidence-out')['from_num']);
    $suite->same('', $row('evidence-out')['to_num']);
    $suite->same('outbound', $row('evidence-fallback')['direction']);
    $suite->same('alice', $row('evidence-fallback')['from_num']);
    $suite->same('inbound', $row('evidence-unspecified')['direction']);
    $suite->same('15557654321', $row('evidence-unspecified')['to_num']);
    // A partial status update retains addresses and direction but uses local
    // receipt time for status ordering; the timestamp is not provider evidence.
    $suite->true($apply(['id'=>'evidence-out','messagesession-id'=>'evidence-session','status'=>'delivered'], '2026-01-02T05:00:00Z'));
    $updated = $row('evidence-out');
    $suite->same('outbound', $updated['direction']); $suite->same('15550002222', $updated['from_num']);
    $suite->same('', $updated['to_num']); $suite->same('delivered', $updated['status']);
    $suite->same('2026-01-02T05:00:00Z', $updated['status_updated_at']);
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('webhook evidence inventory counts only fixed metadata without disclosing payloads', function () use ($suite): void {
    $pdo = phase4Database();
    $insert = $pdo->prepare("INSERT INTO webhook_events (model,dedupe_key,payload_ciphertext,received_at) VALUES (:model,:key,:payload,'now')");
    $payloads = [
        'one'=>json_encode(['from-number'=>'private-from','terminating-number'=>'private-to','timestamp'=>'time-value','status'=>'delivered','revision'=>null,'updated_at'=>'anything','text'=>'PRIVATE BODY']),
        'two'=>json_encode(['from_number'=>'','to_number'=>null,'timestamp'=>[],'status'=>false]),
        'three'=>json_encode(['from-number'=>null,'from_number'=>'number','dialed'=>'dest','message-timestamp'=>'date','message_status'=>'sent','version'=>'v']),
        'four'=>'{}',
        'five'=>'not json',
        'six'=>'[]',
        'broken'=>'failure',
    ];
    foreach ($payloads as $key=>$payload) $insert->execute([':model'=>'message',':key'=>$key,':payload'=>$payload]);
    $insert->execute([':model'=>'message',':key'=>'oversized',':payload'=>str_repeat('X',1500001)]);
    $insert->execute([':model'=>'messagesession',':key'=>'ignored',':payload'=>'PRIVATE SESSION']);
    $pdo->exec('PRAGMA query_only=ON');
    $pdo->beginTransaction();
    $inventory = new \SmsApp\Messaging\SharedWebhookEvidenceInventory($pdo, static function (string $value): string {
        if ($value === 'failure') throw new RuntimeException('PRIVATE ERROR');
        return $value;
    });
    $counts = $inventory->inspect();
    $suite->true($pdo->inTransaction());
    $pdo->commit();
    $suite->same(8, $counts['scanned_message_events']);
    $suite->same(0, $counts['older_events_not_scanned']);
    $suite->same(1, $counts['ciphertext_oversized']);
    $suite->same(1, $counts['decrypt_failed']);
    $suite->same(2, $counts['invalid_payload']);
    $suite->same(4, $counts['valid_message_payloads']);
    $suite->same(1, $counts['from_field_absent']);
    $suite->same(2, $counts['from_field_nonempty']);
    $suite->same(1, $counts['from_field_empty_or_nontext']);
    $suite->same(1, $counts['to_field_absent']);
    $suite->same(2, $counts['to_field_nonempty']);
    $suite->same(1, $counts['to_field_empty_or_nontext']);
    $suite->same(1, $counts['timestamp_field_absent']);
    $suite->same(2, $counts['timestamp_field_nonempty']);
    $suite->same(1, $counts['timestamp_field_empty_or_nontext']);
    $suite->same(1, $counts['status_field_absent']);
    $suite->same(2, $counts['status_field_nonempty']);
    $suite->same(1, $counts['status_field_empty_or_nontext']);
    $suite->same(2, $counts['candidate_revision_key_present']);
    $suite->same(1, $counts['candidate_update_time_key_present']);
    $suite->true(!str_contains((string) json_encode($counts), 'PRIVATE'));
    $suite->same(9, (int) $pdo->query('SELECT COUNT(*) FROM webhook_events')->fetchColumn());
});

$suite->run('webhook evidence inventory bounds recent events and fails closed on oversized decrypted content', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->beginTransaction();
    $insert = $pdo->prepare("INSERT INTO webhook_events (model,dedupe_key,payload_ciphertext,received_at) VALUES ('message',:key,'{}','now')");
    for ($i=0; $i<10001; $i++) $insert->execute([':key'=>'bulk-'.$i]);
    $pdo->commit();
    $inventory = new \SmsApp\Messaging\SharedWebhookEvidenceInventory($pdo, static fn (string $value): string => str_repeat('z',1048577));
    $pdo->exec('PRAGMA query_only=ON'); $pdo->beginTransaction();
    $result = $inventory->inspect(); $pdo->commit();
    $suite->same(10000, $result['scanned_message_events']);
    $suite->same(1, $result['older_events_not_scanned']);
    $suite->same(10000, $result['plaintext_oversized']);
    $suite->same(0, $result['valid_message_payloads']);
    $suite->same(10001, (int) $pdo->query('SELECT COUNT(*) FROM webhook_events')->fetchColumn());
});

$suite->run('webhook evidence reports sender fallback and first-scalar alias masking', function () use ($suite): void {
    $pdo = phase4Database();
    $insert = $pdo->prepare("INSERT INTO webhook_events (model,dedupe_key,payload_ciphertext,received_at) VALUES ('message',:key,:payload,'now')");
    $events = [
        ['from-user-id'=>'15551234567','terminating-number'=>'15557654321','direction'=>'term'],
        ['from_user_id'=>'extension@example.invalid','dialed'=>'15557654321','direction'=>'orig'],
        ['from-number'=>'','from_number'=>'15551234567','from-user-id'=>'15551234567',
            'terminating-number'=>'','dialed'=>'15557654321','timestamp'=>'','message-timestamp'=>'2026-01-01',
            'status'=>'','delivery_status'=>'sent','direction'=>'unknown'],
        ['from-number'=>'15551234567','to-number'=>'15557654321'],
        ['from-number'=>false,'terminating-number'=>false],
    ];
    foreach ($events as $i=>$event) $insert->execute([':key'=>'alias-'.$i,':payload'=>json_encode($event, JSON_THROW_ON_ERROR)]);
    $pdo->exec('PRAGMA query_only=ON'); $pdo->beginTransaction();
    $counts = (new \SmsApp\Messaging\SharedWebhookEvidenceInventory($pdo, static fn (string $v): string => $v))->inspect();
    $pdo->commit();
    $suite->same(5, $counts['valid_message_payloads']);
    $suite->same(3, $counts['from_user_field_nonempty']);
    $suite->same(2, $counts['from_user_field_absent']);
    $suite->same(1, $counts['effective_from_number_nonempty']);
    $suite->same(4, $counts['effective_from_number_empty']);
    $suite->same(2, $counts['empty_from_fallback_phone_like']);
    $suite->same(1, $counts['empty_from_fallback_non_phone']);
    $suite->same(1, $counts['empty_from_fallback_empty']);
    $suite->same(1, $counts['selected_to_terminating']);
    $suite->same(1, $counts['selected_to_dialed']);
    $suite->same(1, $counts['selected_to_number']);
    $suite->same(2, $counts['selected_to_empty']);
    $suite->same(1, $counts['from_alias_masked_nonempty']);
    $suite->same(1, $counts['to_alias_masked_nonempty']);
    $suite->same(1, $counts['timestamp_alias_masked_nonempty']);
    $suite->same(1, $counts['status_alias_masked_nonempty']);
    $suite->same(1, $counts['explicit_inbound_direction']);
    $suite->same(1, $counts['explicit_outbound_direction']);
    $suite->same(3, $counts['direction_missing_or_other']);
    $suite->true(!str_contains((string) json_encode($counts), '15551234567'));
});

$suite->run('webhook dialed comparisons are bounded owner-scoped observations', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,timezone,created_at,updated_at) VALUES ('other','other@example.invalid','hash','user','active','UTC','now','now');
        INSERT INTO sessions_cache (owner_user_id,ns_domain,session_id,smsani,remote,created_at,updated_at) VALUES
        (1,'example.invalid','one','15551111111','15552222222','now','now'),
        (1,'example.invalid','same','15551111111','15551111111','now','now'),
        (1,'example.invalid','invalid','15551111111','not-a-phone','now','now'),
        (2,'example.invalid','private','15551111111','15552222222','now','now')");
    $insert = $pdo->prepare("INSERT INTO webhook_events (model,dedupe_key,payload_ciphertext,received_at,owner_user_id) VALUES ('message',:key,:payload,'now',:owner)");
    $events = [
        [1,'one','in','+1 (555) 111-1111'], [1,'one','in','15552222222'],
        [1,'same','in','15551111111'], [1,'one','in','15553333333'],
        [1,'one','in','bad'], [1,'invalid','in','15551111111'],
        [1,'private','in','15551111111'], [null,'one','in','15551111111'],
        [1,'one','out','15552222222'], [1,'one','other','15552222222'],
    ];
    foreach ($events as $i=>[$owner,$session,$direction,$dialed]) {
        $insert->execute([':key'=>'dialed-'.$i,':owner'=>$owner,':payload'=>json_encode(['messagesession-id'=>$session,'direction'=>$direction,'dialed'=>$dialed], JSON_THROW_ON_ERROR)]);
    }
    $pdo->exec('PRAGMA query_only=ON'); $pdo->beginTransaction();
    $result = (new \SmsApp\Messaging\SharedWebhookEvidenceInventory($pdo, static fn (string $v): string => $v))->inspect();
    $pdo->commit();
    foreach (['matches_local_only','matches_remote_only','matches_both','matches_neither','invalid_dialed','invalid_cached_numbers','session_not_found','no_owner_or_session'] as $state) {
        $suite->same(1, $result['dialed_inbound_'.$state]);
    }
    $suite->same(1, $result['dialed_outbound_matches_remote_only']);
    $suite->same(10, $result['selected_to_dialed']);
    $suite->true(!str_contains((string) json_encode($result), '15551111111'));
    $suite->same(10, (int) $pdo->query('SELECT COUNT(*) FROM webhook_events')->fetchColumn());
});

$suite->run('webhook evidence inventory opens native encrypted events without exposing them', function () use ($suite): void {
    $pdo = phase4Database();
    $crypto = new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    $other = new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    $insert = $pdo->prepare("INSERT INTO webhook_events (model,dedupe_key,payload_ciphertext,received_at) VALUES ('message',:key,:payload,'now')");
    $insert->execute([':key'=>'encrypted-valid',':payload'=>$crypto->encrypt(json_encode(['from-number'=>'SECRET','terminating-number'=>'OTHER','text'=>'PRIVATE'], JSON_THROW_ON_ERROR))]);
    $insert->execute([':key'=>'encrypted-wrong-key',':payload'=>$other->encrypt('{}')]);
    $pdo->exec('PRAGMA query_only=ON'); $pdo->beginTransaction();
    $result = (new \SmsApp\Messaging\SharedWebhookEvidenceInventory($pdo, [$crypto,'decrypt']))->inspect();
    $pdo->commit();
    $suite->same(2, $result['scanned_message_events']);
    $suite->same(1, $result['valid_message_payloads']);
    $suite->same(1, $result['decrypt_failed']);
    $suite->same(1, $result['from_field_nonempty']);
    $suite->same(1, $result['to_field_nonempty']);
    $suite->true(!str_contains((string) json_encode($result), 'SECRET'));
    $suite->true(!str_contains((string) json_encode($result), 'PRIVATE'));
});

$suite->run('shared consent inventory detects candidate cross-owner conflicts without inferring consent', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at)
        VALUES ('consent-other','other@example.invalid','hash','user','disabled','now','now');
        INSERT INTO consent_log (owner_user_id,sms_number,remote_number,consent_status,source,occurred_at,retained_until) VALUES
        (1,'15557654321','15550002222','opted_in','manual','2026-01-01','later'),
        (1,'15557654321','15550002222','revoked','manual','2026-01-02','later'),
        (2,'+1 (555) 765-4321','5550002222','opted_in','manual','2026-01-03','later'),
        (1,'15557654321','15550003333','opted_out','manual','2026-01-01','later'),
        (1,'15557654321','15550003333','opted_in','manual','2026-01-01','later'),
        (2,'15557654321','15550003333','opted_in','manual','2026-01-01','later'),
        (2,'not-a-number','15550003333','opted_out','manual','2026-01-01','later');
        INSERT INTO opt_outs (owner_user_id,sms_number,remote_number,source,opted_out_at,opted_in_at,created_at,updated_at) VALUES
        (1,'15557654321','15550003333','manual','2026-01-01',NULL,'now','now'),
        (1,'+1 555 765 4321','5550003333','manual','2026-01-01','2026-01-02','now','now'),
        (2,'bad','15550002222','manual','2026-01-01',NULL,'now','now')");
    $pdo->exec('PRAGMA query_only=ON');
    $pdo->beginTransaction();
    $result = (new \SmsApp\Messaging\SharedConsentInventory($pdo))->inspect();
    $pdo->commit();
    $suite->same(7, $result['consent_rows']);
    $suite->same(3, $result['opt_out_rows']);
    $suite->same(1, $result['consent_rows_invalid_number']);
    $suite->same(1, $result['opt_out_rows_invalid_number']);
    $suite->same(2, $result['valid_normalized_pairs']);
    $suite->same(5, $result['valid_owner_exact_pairs']);
    $suite->same(2, $result['pairs_with_multiple_owners']);
    $suite->same(2, $result['multi_owner_pairs_with_block']);
    $suite->same(2, $result['multi_owner_pairs_with_block_and_nonblock']);
    $suite->same(1, $result['pairs_with_multiple_exact_representations_for_one_owner']);
    $suite->same(false, $pdo->inTransaction());
});

$suite->run('shared consent inventory does not treat one owner or absent history as another owner consent', function () use ($suite): void {
    $pdo = phase4Database();
    $inventory = new \SmsApp\Messaging\SharedConsentInventory($pdo);
    $suite->same(0, $inventory->inspect()['valid_normalized_pairs']);
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at)
        VALUES ('absent-consent','absent@example.invalid','hash','user','active','now','now');
        INSERT INTO consent_log (owner_user_id,sms_number,remote_number,consent_status,source,occurred_at,retained_until) VALUES
        (1,'15557654321','15550002222','revoked','manual','2026-01-01','later'),
        (1,'+1 555 765 4321','5550002222','opted_in','manual','2026-01-02','later')");
    $counts = $inventory->inspect();
    $suite->same(1, $counts['valid_normalized_pairs']);
    $suite->same(1, $counts['pairs_with_multiple_exact_representations_for_one_owner']);
    $suite->same(0, $counts['pairs_with_multiple_owners']);
    $suite->same(0, $counts['multi_owner_pairs_with_block_and_nonblock']);
    $pdo->exec("INSERT INTO consent_log (owner_user_id,sms_number,remote_number,consent_status,source,occurred_at,retained_until)
        VALUES (2,'15557654321','15550002222','revoked','manual','2026-01-03','later')");
    $counts = $inventory->inspect();
    $suite->same(1, $counts['pairs_with_multiple_owners']);
    $suite->same(1, $counts['multi_owner_pairs_with_block_and_nonblock']); // different owner vs alternate exact spelling
    $pdo->exec("UPDATE consent_log SET consent_status='revoked' WHERE consent_status='opted_in'");
    $counts = $inventory->inspect();
    $suite->same(1, $counts['multi_owner_pairs_with_block']);
    $suite->same(0, $counts['multi_owner_pairs_with_block_and_nonblock']);
});

$suite->run('fixture provisioning grants a membership and multiple numbers atomically', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("UPDATE users SET role='super_admin' WHERE id=1;
        INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('provision-target','target@example.invalid','hash','user','active','now','now'),
        ('provision-disabled','disabled@example.invalid','hash','user','disabled','now','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES
        ('15550003333','example.invalid','alice','second',1,'now','now'),
        ('15550004444','example.invalid','alice','inactive',0,'now','now'),
        ('15550005555','example.invalid','bob','different identity',1,'now','now');
        INSERT INTO provider_identities (ns_user,ns_domain,created_at) VALUES ('bob','example.invalid','now')");
    $provision = new \SmsApp\Administration\SharedAccessProvisioning($pdo);
    $suite->throws(static fn () => $provision->grant(2,2,1,[1]));
    $suite->throws(static fn () => $provision->grant(1,3,1,[1]));
    $suite->throws(static fn () => $provision->grant(1,2,1,[1,4]));
    $suite->throws(static fn () => $provision->grant(1,2,1,[]));
    $suite->throws(static fn () => $provision->grant(1,2,1,[1,'2']));
    $suite->throws(static fn () => $provision->grant(1,2,1,array_fill(0,101,1)));
    $suite->throws(static fn () => $provision->grant(1,2,1,[1,3])); // inactive after first number
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM provider_identity_memberships WHERE user_id=2')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE user_id=2')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $pdo->exec("CREATE TRIGGER provision_fail BEFORE INSERT ON user_numbers WHEN NEW.user_id=2 AND NEW.sms_number_id=2 BEGIN SELECT RAISE(ABORT,'fixture_failure'); END");
    $pdo->beginTransaction();
    $pdo->exec("UPDATE users SET timezone='UTC' WHERE id=2");
    $suite->throws(static fn () => $provision->grant(1,2,1,[1,2]));
    $suite->true($pdo->inTransaction());
    $suite->same('UTC', $pdo->query('SELECT timezone FROM users WHERE id=2')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM provider_identity_memberships WHERE user_id=2')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE user_id=2')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $pdo->commit();
    $pdo->exec('DROP TRIGGER provision_fail');
    $pdo->exec("CREATE TRIGGER provision_audit_fail BEFORE INSERT ON audit_log
        WHEN NEW.action='sms_number.assignment_granted' AND NEW.entity_id='2:2' BEGIN SELECT RAISE(ABORT,'audit_failure'); END");
    $suite->throws(static fn () => $provision->grant(1,2,1,[1,2]));
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE user_id=2')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM provider_identity_memberships WHERE user_id=2')->fetchColumn());
    $pdo->exec('DROP TRIGGER provision_audit_fail');
    $suite->same(['membership_created'=>true,'assignments_created'=>2], $provision->grant(1,2,1,[1,2,1]));
    $suite->same(3, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $suite->same(['membership_created'=>false,'assignments_created'=>0], $provision->grant(1,2,1,[2,1]));
    $suite->same(3, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $pdo->exec("INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at)
        VALUES (1,1,'provision-shared','example.invalid','15557654321','now','now')");
    $suite->true((new SharedArchiveReader($pdo))->resolveAccess(2,1) !== null);
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('fixture provisioning respects caller rollback and refuses disabled foreign keys', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("UPDATE users SET role='super_admin' WHERE id=1;
        INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at)
        VALUES ('provision-rollback','rollback@example.invalid','hash','user','active','now','now')");
    $provision = new \SmsApp\Administration\SharedAccessProvisioning($pdo);
    $pdo->beginTransaction();
    $suite->same(['membership_created'=>true,'assignments_created'=>1], $provision->grant(1,2,1,[1]));
    $suite->true($pdo->inTransaction());
    $pdo->rollBack();
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM provider_identity_memberships WHERE user_id=2')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE user_id=2')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $pdo->exec('PRAGMA foreign_keys=OFF');
    $suite->throws(static fn () => $provision->grant(1,2,1,[1]));
    $suite->same(false, $pdo->inTransaction());
    $pdo->exec('PRAGMA foreign_keys=ON');
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('fixture withdrawal rolls back incomplete removals and revokes selected access atomically', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("UPDATE users SET role='super_admin' WHERE id=1;
        INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('withdraw-target','target@example.invalid','hash','user','active','now','now'),
        ('withdraw-other','other@example.invalid','hash','user','active','now','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES
        ('15550003333','example.invalid','alice','second',1,'now','now'),
        ('15550004444','example.invalid','bob','other identity',1,'now','now');
        INSERT INTO provider_identities (ns_user,ns_domain,created_at) VALUES ('bob','example.invalid','now');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at)
        VALUES (1,1,'withdraw-test','example.invalid','15557654321','now','now')");
    $grant = new \SmsApp\Administration\SharedAccessProvisioning($pdo);
    $withdraw = new \SmsApp\Administration\SharedAccessWithdrawal($pdo);
    $grant->grant(1,2,1,[1,2]);
    $grant->grant(1,3,1,[1]);
    $pdo->exec("INSERT INTO notification_preferences (owner_user_id,email_enabled,created_at,updated_at)
        VALUES (2,1,'now','now'),(3,1,'now','now');
        INSERT INTO shared_messages (conversation_id,ns_message_id,direction,occurred_at,created_at,updated_at)
        VALUES (1,'withdraw-message','inbound','now','now','now');
        CREATE TABLE fixture_shared_notification_queue (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            shared_message_id INTEGER NOT NULL REFERENCES shared_messages(id) ON DELETE CASCADE,
            recipient_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            status TEXT NOT NULL CHECK(status IN ('pending','cancelled')),
            created_at TEXT NOT NULL, UNIQUE(shared_message_id,recipient_user_id))");
    $queue = new SharedArchiveNotificationQueuePrototype($pdo);
    $suite->same(2, $queue->enqueue(1));
    $row = (int) $pdo->query('SELECT id FROM fixture_shared_notification_queue WHERE recipient_user_id=2')->fetchColumn();
    $reader = new SharedArchiveReader($pdo);
    $suite->true($reader->resolveAccess(2,1) !== null);
    $suite->same(2, $queue->pendingRecipient($row)['user_id']);
    $before = (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
    $suite->throws(static fn () => $withdraw->revoke(2,2,1,[1],false));
    $suite->throws(static fn () => $withdraw->revoke(1,2,1,[1,3],false));
    $suite->throws(static fn () => $withdraw->revoke(1,2,1,[],false));
    $suite->throws(static fn () => $withdraw->revoke(1,2,1,[1,'2'],false));
    $suite->throws(static fn () => $withdraw->revoke(1,2,1,array_fill(0,101,1),false));
    $suite->throws(static fn () => $withdraw->revoke(1,2,1,[1],true)); // second assignment remains
    $suite->same(2, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE user_id=2')->fetchColumn());
    $suite->same($before, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $suite->true($reader->resolveAccess(2,1) !== null);
    $pdo->exec("UPDATE sms_numbers SET active=0 WHERE id=2;
        CREATE TRIGGER withdrawal_audit_fail BEFORE INSERT ON audit_log
        WHEN NEW.action='provider_identity.membership_revoked' BEGIN SELECT RAISE(ABORT,'audit failure'); END");
    $pdo->beginTransaction();
    $pdo->exec("UPDATE users SET timezone='UTC' WHERE id=2");
    $suite->throws(static fn () => $withdraw->revoke(1,2,1,[1,2],true));
    $suite->true($pdo->inTransaction());
    $suite->same('UTC', $pdo->query('SELECT timezone FROM users WHERE id=2')->fetchColumn());
    $suite->same(2, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE user_id=2')->fetchColumn());
    $suite->same($before, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $pdo->commit();
    $pdo->exec('DROP TRIGGER withdrawal_audit_fail');
    $pdo->beginTransaction();
    $suite->same(['assignments_removed'=>2,'membership_removed'=>true], $withdraw->revoke(1,2,1,[1,2,1],true));
    $suite->same(null, $reader->resolveAccess(2,1));
    $suite->same(null, $queue->pendingRecipient($row));
    $pdo->rollBack();
    $suite->true($reader->resolveAccess(2,1) !== null);
    $suite->same($before, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $suite->same(['assignments_removed'=>2,'membership_removed'=>true], $withdraw->revoke(1,2,1,[1,2],true));
    $suite->same(null, $reader->resolveAccess(2,1));
    $suite->same(null, $queue->pendingRecipient($row));
    $suite->same('pending', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=' . $row)->fetchColumn()); // no implicit cancellation
    $suite->same(true, $queue->cancelIfIneligible($row));
    $suite->true($reader->resolveAccess(3,1) !== null);
    $suite->same($before+3, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $suite->same(['assignments_removed'=>0,'membership_removed'=>false], $withdraw->revoke(1,2,1,[1,2],true));
    $suite->same($before+3, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('fixture withdrawal preserves legacy links and supports assignment-only or membership-only removal', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("UPDATE users SET role='super_admin' WHERE id=1;
        INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at)
        VALUES ('withdraw-mode','mode@example.invalid','hash','user','active','now','now')");
    $withdraw = new \SmsApp\Administration\SharedAccessWithdrawal($pdo);
    $suite->throws(static fn () => $withdraw->revoke(1,1,1,[1],true)); // legacy-linked membership is protected
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE user_id=1 AND sms_number_id=1')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    (new \SmsApp\Administration\SharedAccessProvisioning($pdo))->grant(1,2,1,[1]);
    $suite->same(['assignments_removed'=>1,'membership_removed'=>false], $withdraw->revoke(1,2,1,[1],false));
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM provider_identity_memberships WHERE user_id=2')->fetchColumn());
    $suite->same(['assignments_removed'=>0,'membership_removed'=>true], $withdraw->revoke(1,2,1,[],true));
    $pdo->exec('PRAGMA foreign_keys=OFF');
    $suite->throws(static fn () => $withdraw->revoke(1,1,1,[1],false));
    $suite->same(false, $pdo->inTransaction());
    $pdo->exec('PRAGMA foreign_keys=ON');
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared archive standalone access owns a consistent transaction and preserves caller transactions', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at)
        VALUES (1,1,'snapshot-access','example.invalid','15557654321','now','now')");
    $reader = new SharedArchiveReader($pdo);
    $suite->same(['conversation_id'=>1,'identity_id'=>1,'sms_number_id'=>1], $reader->resolveAccess(1,1));
    $suite->same(false, $pdo->inTransaction());
    $suite->same(null, $reader->resolveAccess(1,999));
    $suite->same(false, $pdo->inTransaction());
    $pdo->beginTransaction();
    $pdo->exec("INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at)
        VALUES ('5557654321','example.invalid','alice','duplicate',0,'now','now')");
    $suite->same(null, $reader->resolveAccess(1,1));
    $suite->true($pdo->inTransaction());
    $pdo->rollBack();
    $suite->same(['conversation_id'=>1,'identity_id'=>1,'sms_number_id'=>1], $reader->resolveAccess(1,1));
    $pdo->exec('DROP TABLE user_numbers');
    $suite->throws(static fn () => $reader->resolveAccess(1,1));
    $suite->same(false, $pdo->inTransaction());
    $pdo->beginTransaction();
    $suite->throws(static fn () => $reader->resolveAccess(1,1));
    $suite->true($pdo->inTransaction());
    $pdo->rollBack();
});

$suite->run('shared fixture withdrawal and archive access expose snapshot limits and block stale writes', function () use ($suite): void {
    $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sms-access-race-' . bin2hex(random_bytes(12)) . '.sqlite';
    $a = null; $b = null; $reader = null; $export = null; $eligibility = null;
    try {
        $options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC];
        $a = new PDO('sqlite:' . $path, null, null, $options);
        $a->exec('PRAGMA foreign_keys=ON');
        $suite->same('wal', strtolower((string) $a->query('PRAGMA journal_mode=WAL')->fetchColumn()));
        $a->exec('PRAGMA busy_timeout=0');
        (new Migrator())->migrate($a, dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations');
        $a->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
            ('race-admin','admin@example.invalid','hash','super_admin','active','now','now'),
            ('race-shared','shared@example.invalid','hash','user','active','now','now');
            INSERT INTO user_ns_links (user_id,ns_user,ns_domain,timezone,created_at,updated_at) VALUES (1,'alice','example.invalid','UTC','now','now');
            INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES ('15557654321','example.invalid','alice','Support',1,'now','now');
            INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,1,'now');
            INSERT INTO notification_preferences (owner_user_id,email_enabled,created_at,updated_at) VALUES (2,1,'now','now');
            INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,last_status,created_at,updated_at)
                VALUES (1,1,'withdraw-race','example.invalid','15557654321','unread','now','now');
            INSERT INTO shared_messages (conversation_id,ns_message_id,direction,text,occurred_at,created_at,updated_at)
                VALUES (1,'withdraw-race-message','inbound','synthetic','2026-01-01T00:00:00Z','now','now')");
        (new \SmsApp\Administration\SharedAccessProvisioning($a))->grant(1,2,1,[1]);
        $b = new PDO('sqlite:' . $path, null, null, $options);
        $b->exec('PRAGMA foreign_keys=ON'); $b->exec('PRAGMA busy_timeout=0');
        $reader = new SharedArchiveReader($a);
        $export = new SharedArchiveExport($a);
        $eligibility = new SharedArchiveNotificationEligibility($a);
        $a->beginTransaction();
        $suite->true($reader->resolveAccess(2,1) !== null); // establish a read snapshot
        $suite->same(['user_id'=>2,'email'=>'shared@example.invalid'], $eligibility->recipient(1,2));
        $suite->same(['assignments_removed'=>1,'membership_removed'=>true], (new \SmsApp\Administration\SharedAccessWithdrawal($b))->revoke(1,2,1,[1],true));
        $suite->true($reader->resolveAccess(2,1) !== null); // snapshot still sees prior authorization
        $suite->true(str_contains($export->export(2,1,'text')['bytes'], 'synthetic'));
        $suite->same(['user_id'=>2,'email'=>'shared@example.invalid'], $eligibility->recipient(1,2));
        try {
            $reader->setReadStatus(2,1,false);
            throw new RuntimeException('Expected stale SQLite write to fail');
        } catch (PDOException $exception) {
            $suite->same(5, ((int) ($exception->errorInfo[1] ?? 0)) & 0xff);
        }
        $suite->true($a->inTransaction());
        $a->rollBack();
        $suite->same(null, $reader->resolveAccess(2,1));
        $suite->throws(static fn () => $export->export(2,1,'text'));
        $suite->same(null, $eligibility->recipient(1,2));
        $suite->throws(static fn () => $reader->setReadStatus(2,1,false));
        $suite->same(null, $b->query('SELECT local_read_status FROM shared_conversations WHERE id=1')->fetchColumn());
        $suite->same([], $b->query('PRAGMA foreign_key_check')->fetchAll());
    } finally {
        if ($a instanceof PDO && $a->inTransaction()) $a->rollBack();
        if ($b instanceof PDO && $b->inTransaction()) $b->rollBack();
        $reader = null; $export = null; $eligibility = null; $a = null; $b = null;
        @unlink($path . '-wal'); @unlink($path . '-shm'); @unlink($path);
    }
});

$suite->run('shared queued work inventory counts scoped prepared assignments without changing work', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('queue-disabled','disabled@example.invalid','hash','user','disabled','now','now'),
        ('queue-other','other@example.invalid','hash','user','active','now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (2,1,'now','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES
        ('15550003333','example.invalid','alice','inactive',0,'now','now'),
        ('15550004444','example.invalid','alice','active',1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,2,'now'),(2,1,'now'),(3,3,'now');
        INSERT INTO scheduled_messages (owner_user_id,sms_number,recipient_number,body,scheduled_at,timezone,status,created_at,updated_at) VALUES
        (1,'15557654321','private','private body','now','UTC','queued','now','now'),
        (1,'15550003333','private','private body','now','UTC','queued','now','now'),
        (1,'15550004444','private','private body','now','UTC','queued','now','now'),
        (2,'15557654321','private','private body','now','UTC','queued','now','now'),
        (3,'15550004444','private','private body','now','UTC','queued','now','now'),
        (1,'15557654321','private','private body','now','UTC','claimed','now','now'),
        (1,'15557654321','private','private body','now','UTC','sent','now','now');
        INSERT INTO campaigns (owner_user_id,name,sms_number,body,status,created_at,updated_at) VALUES
        (1,'private','15557654321','private body','running','now','now'),
        (3,'private','15550004444','private body','paused','now','now'),
        (1,'private','15557654321','private body','draft','now','now');
        INSERT INTO campaign_recipients (campaign_id,recipient_number,status,created_at,updated_at) VALUES
        (1,'private-1','queued','now','now'),(1,'private-2','sending','now','now'),
        (2,'private-3','queued','now','now'),(3,'private-4','queued','now','now')");
    $before = (int) $pdo->query('SELECT total_changes()')->fetchColumn();
    $pdo->exec('PRAGMA query_only=ON'); $pdo->beginTransaction();
    $inventory = new \SmsApp\Messaging\SharedQueuedWorkInventory($pdo);
    $result = $inventory->inspect();
    $suite->true($pdo->inTransaction()); $pdo->commit();
    $suite->same(5, $result['scheduled_queued_total']);
    $suite->same(4, $result['scheduled_queued_exact_assignment']);
    $suite->same(1, $result['scheduled_queued_no_exact_assignment']);
    $suite->same(1, $result['scheduled_queued_prepared_active_match']);
    $suite->same(4, $result['scheduled_queued_no_prepared_active_match']);
    $suite->same(1, $result['scheduled_claimed_prepared_active_match']);
    $suite->same(2, $result['campaign_queued_recipients_total']);
    $suite->same(2, $result['campaign_queued_recipients_exact_assignment']);
    $suite->same(1, $result['campaign_queued_recipients_prepared_active_match']);
    $suite->same(1, $result['campaign_sending_recipients_prepared_active_match']);
    $suite->same(1, $result['other_campaign_queued_recipients_total']);
    $suite->same(1, $result['other_campaign_queued_recipients_prepared_active_match']);
    $suite->same(0, $result['other_campaign_sending_recipients_total']);
    $suite->same($before, (int) $pdo->query('SELECT total_changes()')->fetchColumn());
    $suite->true(!str_contains((string) json_encode($result), 'private'));
    $suite->true(!str_contains((string) json_encode($result), '15557654321'));
    $suite->same(7, (int) $pdo->query('SELECT COUNT(*) FROM scheduled_messages')->fetchColumn());
});

$suite->run('queued work inventory reports orphan references without silently dropping them', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("PRAGMA foreign_keys=OFF;
        INSERT INTO scheduled_messages (owner_user_id,sms_number,recipient_number,body,scheduled_at,timezone,status,created_at,updated_at) VALUES
        (999,'15550000001','private','body','now','UTC','queued','now','now'),
        (999,'15550000001','private','body','now','UTC','claimed','now','now'),
        (999,'15550000001','private','body','now','UTC','sent','now','now');
        INSERT INTO campaigns (owner_user_id,name,sms_number,body,status,created_at,updated_at) VALUES
        (999,'private','15550000001','body','running','now','now'),
        (999,'private','15550000001','body','draft','now','now');
        INSERT INTO campaign_recipients (campaign_id,recipient_number,status,created_at,updated_at) VALUES
        (999,'private-1','queued','now','now'),(999,'private-2','sending','now','now'),(999,'private-3','sent','now','now'),
        (1,'private-4','queued','now','now'),(2,'private-5','sending','now','now');
        PRAGMA foreign_keys=ON");
    $before = (int) $pdo->query('SELECT total_changes()')->fetchColumn();
    $pdo->exec('PRAGMA query_only=ON'); $pdo->beginTransaction();
    $result = (new \SmsApp\Messaging\SharedQueuedWorkInventory($pdo))->inspect();
    $pdo->commit();
    $suite->same(1, $result['orphan_queued_campaign_recipients']);
    $suite->same(1, $result['orphan_sending_campaign_recipients']);
    $suite->same(1, $result['queued_scheduled_missing_owner']);
    $suite->same(1, $result['claimed_scheduled_missing_owner']);
    $suite->same(1, $result['queued_campaign_recipients_missing_owner']);
    $suite->same(1, $result['sending_campaign_recipients_missing_owner']);
    $suite->same(1, $result['campaign_queued_recipients_total']);
    $suite->same(1, $result['other_campaign_sending_recipients_total']);
    $suite->same(1, $result['scheduled_queued_no_prepared_active_match']);
    $suite->same($before, (int) $pdo->query('SELECT total_changes()')->fetchColumn());
    $suite->true(!str_contains((string) json_encode($result), 'private'));
});

$suite->run('shared fixture lifecycle combines backfill permissions state export and notification revocation', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("UPDATE users SET role='super_admin' WHERE id=1;
        INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('lifecycle-shared','shared@example.invalid','hash','user','active','now','now'),
        ('lifecycle-isolated','isolated@example.invalid','hash','user','active','now','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at)
        VALUES ('15550003333','example.invalid','alice','second',1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,2,'now');
        INSERT INTO notification_preferences (owner_user_id,email_enabled,created_at,updated_at)
        VALUES (1,1,'now','now'),(2,1,'now','now'),(3,1,'now','now');
        CREATE TABLE fixture_shared_notification_queue (
          id INTEGER PRIMARY KEY AUTOINCREMENT,
          shared_message_id INTEGER NOT NULL REFERENCES shared_messages(id) ON DELETE CASCADE,
          recipient_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
          status TEXT NOT NULL CHECK(status IN ('pending','cancelled')),
          created_at TEXT NOT NULL, UNIQUE(shared_message_id,recipient_user_id))");
    insertPhase5InboundMessage($pdo, 1, 'lifecycle-one', 'first private body', '15550002222', '15557654321');
    insertPhase5InboundMessage($pdo, 1, 'lifecycle-two', 'second private body', '15550002222', '15550003333');
    $pdo->exec("UPDATE sessions_cache SET local_read_status='unread' WHERE session_id LIKE 'phase5-session-lifecycle-%'");
    $membership = new SharedIdentityMembershipGrant($pdo);
    $suite->same(true, $membership->grant(1, 2, 1));
    $suite->same(true, $membership->grant(1, 3, 1));
    $grant = new SharedNumberGrant($pdo);
    $revoke = new SharedNumberRevocation($pdo);
    $suite->same(true, $grant->grant(1, 2, 1));
    $backfill = new SharedHistoryBackfill($pdo);
    $first = $backfill->copy(1, 'phase5-session-lifecycle-one')['conversation_id'];
    $second = $backfill->copy(1, 'phase5-session-lifecycle-two')['conversation_id'];
    $message = (int) $pdo->query("SELECT id FROM shared_messages WHERE ns_message_id='lifecycle-one'")->fetchColumn();
    $reader = new SharedArchiveReader($pdo);
    $export = new SharedArchiveExport($pdo);
    $counts = new SharedArchiveUnreadCounts($pdo);
    $queue = new SharedArchiveNotificationQueuePrototype($pdo);
    $sender = new SharedArchiveReplySender($pdo);
    $suite->same(1, $sender->resolve(2, $first, 1)['id']);
    $suite->same(null, $sender->resolve(2, $first, 2));
    $suite->same(null, $sender->resolve(3, $first, 1));
    $suite->same('first private body', $reader->conversationSnapshot(2, $first)['messages'][0]['text']);
    $suite->throws(static fn () => $reader->conversationSnapshot(2, $second));
    $suite->throws(static fn () => $reader->conversationSnapshot(3, $first));
    $suite->true(str_contains($export->export(2, $first, 'text')['bytes'], 'first private body'));
    $suite->same(2, $queue->enqueue($message));
    $suite->same(0, $queue->enqueue($message));
    $row = (int) $pdo->query('SELECT id FROM fixture_shared_notification_queue WHERE recipient_user_id=2')->fetchColumn();
    $suite->same(2, $queue->pendingRecipient($row)['user_id']);
    $suite->same(['inbox'=>2,'spam'=>0,'deleted'=>0], $counts->counts(1));
    $suite->same(['inbox'=>1,'spam'=>0,'deleted'=>0], $counts->counts(2));
    (new SharedArchiveBulkActions($pdo))->setReadStatus(2, [$first], false);
    $suite->same(['inbox'=>1,'spam'=>0,'deleted'=>0], $counts->counts(1));
    $suite->same('read', $reader->thread(1, $first)['conversation']['current_status']);
    // A changed archive cannot silently be overwritten by a second copy.
    $suite->throws(static fn () => $backfill->copy(1, 'phase5-session-lifecycle-one'));
    $suite->same('read', $reader->thread(1, $first)['conversation']['current_status']);
    $auditBefore = (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
    $pdo->beginTransaction();
    $suite->same(true, $revoke->revoke(1, 2, 1));
    $suite->same(null, $queue->pendingRecipient($row));
    $suite->same(null, $sender->resolve(2, $first, 1));
    $pdo->rollBack();
    $suite->same($auditBefore, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $suite->same(2, $queue->pendingRecipient($row)['user_id']);
    $suite->same(1, $sender->resolve(2, $first, 1)['id']);
    $suite->same(true, $revoke->revoke(1, 2, 1));
    $suite->same(null, $queue->pendingRecipient($row));
    $suite->same(null, $sender->resolve(2, $first, 1));
    $suite->same(true, (new SharedIdentityMembershipRevocation($pdo))->revoke(1, 2, 1));
    $suite->same(true, $queue->cancelIfIneligible($row));
    $suite->throws(static fn () => $reader->conversationSnapshot(2, $first));
    $suite->throws(static fn () => $export->export(2, $first, 'text'));
    $suite->same(['inbox'=>0,'spam'=>0,'deleted'=>0], $counts->counts(2));
    $suite->same(true, $membership->grant(1, 2, 1));
    $suite->same(true, $grant->grant(1, 2, 1));
    $suite->same(0, $queue->enqueue($message));
    $suite->same(null, $queue->pendingRecipient($row)); // cancellation is terminal in the fixture
    $suite->same('first private body', $reader->conversationSnapshot(2, $first)['messages'][0]['text']);
    $suite->same('first private body', $pdo->query("SELECT text FROM messages WHERE ns_message_id='lifecycle-one'")->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared fixture withdrawal isolates two users and two numbers through claimed notifications', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("UPDATE users SET role='super_admin' WHERE id=1;
        INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('shared-a','shared-a@example.invalid','hash','user','active','now','now'),
        ('shared-b','shared-b@example.invalid','hash','user','active','now','now'),
        ('isolated-c','isolated-c@example.invalid','hash','user','active','now','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at)
        VALUES ('15550003333','example.invalid','alice','second',1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,2,'now');
        INSERT INTO notification_preferences (owner_user_id,email_enabled,created_at,updated_at)
        VALUES (1,1,'now','now'),(2,1,'now','now'),(3,1,'now','now'),(4,1,'now','now');
        CREATE TABLE fixture_shared_notification_queue (
          id INTEGER PRIMARY KEY AUTOINCREMENT, shared_message_id INTEGER NOT NULL REFERENCES shared_messages(id) ON DELETE CASCADE,
          recipient_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
          status TEXT NOT NULL CHECK(status IN ('pending','claimed','sending','sent','uncertain','cancelled')),
          claim_token TEXT, created_at TEXT NOT NULL, UNIQUE(shared_message_id,recipient_user_id))");
    $provision = new SharedAccessProvisioning($pdo);
    $withdraw = new SharedAccessWithdrawal($pdo);
    $suite->same(['membership_created'=>true,'assignments_created'=>2], $provision->grant(1,2,1,[1,2]));
    $suite->same(['membership_created'=>true,'assignments_created'=>1], $provision->grant(1,3,1,[1]));
    insertPhase5InboundMessage($pdo,1,'isolation-a','private first','15550002222','15557654321');
    insertPhase5InboundMessage($pdo,1,'isolation-b','private second','15550002222','15550003333');
    $backfill = new SharedHistoryBackfill($pdo);
    $a = $backfill->copy(1,'phase5-session-isolation-a')['conversation_id'];
    $b = $backfill->copy(1,'phase5-session-isolation-b')['conversation_id'];
    $messageA = (int) $pdo->query("SELECT id FROM shared_messages WHERE ns_message_id='isolation-a'")->fetchColumn();
    $messageB = (int) $pdo->query("SELECT id FROM shared_messages WHERE ns_message_id='isolation-b'")->fetchColumn();
    $reader = new SharedArchiveReader($pdo);
    $preview = new SharedArchiveNotificationPreview($pdo);
    $queue = new SharedArchiveNotificationQueuePrototype($pdo);
    $suite->same('private first', $reader->conversationSnapshot(3,$a)['messages'][0]['text']);
    $suite->throws(static fn () => $reader->conversationSnapshot(3,$b));
    $suite->throws(static fn () => $reader->conversationSnapshot(4,$a));
    $suite->same(null, $preview->forRecipient($messageB,3));
    $suite->same(3, $queue->enqueue($messageA));
    $suite->same(2, $queue->enqueue($messageB));
    $find = $pdo->prepare('SELECT id FROM fixture_shared_notification_queue WHERE shared_message_id=:message AND recipient_user_id=:user');
    $find->execute([':message'=>$messageA,':user'=>2]); $rowA = (int) $find->fetchColumn();
    $find->execute([':message'=>$messageB,':user'=>2]); $rowB = (int) $find->fetchColumn();
    $find->execute([':message'=>$messageA,':user'=>3]); $rowOther = (int) $find->fetchColumn();
    $claimA = $queue->claim($rowA); $claimB = $queue->claim($rowB); $claimOther = $queue->claim($rowOther);
    $suite->true(is_array($claimA) && is_array($claimB) && is_array($claimOther));
    $suite->same(['assignments_removed'=>1,'membership_removed'=>false], $withdraw->revoke(1,2,1,[1],false));
    $suite->same(null, $queue->claimedRecipient($rowA,$claimA['token']));
    $suite->same(null, $queue->beginAttempt($rowA,$claimA['token']));
    $suite->same(true, $queue->cancelClaimIfIneligible($rowA,$claimA['token']));
    $suite->same(2, $queue->claimedRecipient($rowB,$claimB['token'])['user_id']);
    $suite->same(3, $queue->claimedRecipient($rowOther,$claimOther['token'])['user_id']);
    $suite->throws(static fn () => $reader->conversationSnapshot(2,$a));
    $suite->same('private second', $reader->conversationSnapshot(2,$b)['messages'][0]['text']);
    $suite->same(2, $queue->beginAttempt($rowB,$claimB['token'])['user_id']);
    $suite->same(true, $queue->finishAttempt($rowB,$claimB['token'],'unknown'));
    $suite->same('uncertain', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id='.$rowB)->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM smtp_notifications')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shared_notification_archive')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared archive reader enforces number access, paginates tied timestamps, and verifies staged media', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('shared','shared@example.invalid','hash','user','active','now','now'),
        ('other','other@example.invalid','hash','user','active','now','now');
        INSERT INTO provider_identities (ns_user,ns_domain,created_at) VALUES ('bob','example.invalid','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (2,1,'now','now'),(3,2,'now','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES ('15550003333','example.invalid','alice','private',1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,2,'now'),(2,1,'now');
        INSERT INTO sessions_cache (owner_user_id,ns_domain,session_id,remote,smsani,last_status,created_at,updated_at) VALUES
        (1,'example.invalid','archive-shared','15550002222','+1 (555) 765-4321','unread','now','now'),
        (1,'example.invalid','archive-private','15550002222','15550003333','unread','now','now')");
    $insertMessage = $pdo->prepare("INSERT INTO messages (owner_user_id,session_id,ns_message_id,direction,type,status,text,from_num,to_num,occurred_at,created_at,updated_at)
        VALUES (1,:session,:id,:direction,:type,'sent',:text,'15550002222','15557654321',:time,'now','now')");
    $insertMessage->execute([':session'=>'archive-shared',':id'=>'tie-1',':direction'=>'inbound',':type'=>'sms',':text'=>'first at second',':time'=>'2026-01-02 03:04:05']);
    $insertMessage->execute([':session'=>'archive-shared',':id'=>'tie-2',':direction'=>'outbound',':type'=>'sms',':text'=>'second at second',':time'=>'2026-01-02T03:04:05']);
    $insertMessage->execute([':session'=>'archive-shared',':id'=>'tie-3',':direction'=>'inbound',':type'=>'mms',':text'=>'third at second',':time'=>'2026-01-02 03:04:05']);
    $mediaLegacyMessageId = (int) $pdo->lastInsertId();
    $insertMessage->execute([':session'=>'archive-shared',':id'=>'newer-4',':direction'=>'outbound',':type'=>'sms',':text'=>'newest message',':time'=>'2026-01-02 03:04:06']);
    $insertMessage->execute([':session'=>'archive-private',':id'=>'private-1',':direction'=>'inbound',':type'=>'sms',':text'=>'private body',':time'=>'2026-01-02 03:04:05']);
    $privateLegacyMessageId = (int) $pdo->lastInsertId();

    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sms-archive-reader-' . bin2hex(random_bytes(8));
    $source = $root . DIRECTORY_SEPARATOR . 'source';
    $stage = $root . DIRECTORY_SEPARATOR . 'stage';
    $sourceDir = $source . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . '1';
    if (!mkdir($sourceDir, 0700, true) || !mkdir($stage, 0700, true)) {
        throw new RuntimeException('Could not create reader fixture.');
    }
    $remove = static function (string $path) use (&$remove): void {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $remove($path . DIRECTORY_SEPARATOR . $entry);
                }
            }
            @rmdir($path);
        } else {
            @unlink($path);
        }
    };

    try {
        $mediaInsert = $pdo->prepare("INSERT INTO media (owner_user_id,message_id,original_name,mime_type,extension,original_path,compressed_path,thumbnail_path,original_size,compressed_size,sha256,created_at)
            VALUES (1,:message,:name,'image/jpeg','jpg',:original,:compressed,:thumb,8,10,:hash,'now')");
        foreach ([[1, $mediaLegacyMessageId, 'shared photo.jpg'], [2, $privateLegacyMessageId, 'private.jpg']] as [$i, $msgId, $name]) {
            $token = str_repeat((string) $i, 32);
            $prefix = 'storage/media/1/' . $token;
            file_put_contents($sourceDir . DIRECTORY_SEPARATOR . $token . '-original.jpg', 'original');
            file_put_contents($sourceDir . DIRECTORY_SEPARATOR . $token . '-compressed.jpg', 'compress0' . $i);
            file_put_contents($sourceDir . DIRECTORY_SEPARATOR . $token . '-thumb.jpg', 'thumb' . $i);
            $mediaInsert->execute([
                ':message' => $msgId,
                ':name' => $name,
                ':original' => $prefix . '-original.jpg',
                ':compressed' => $prefix . '-compressed.jpg',
                ':thumb' => $prefix . '-thumb.jpg',
                ':hash' => hash('sha256', 'compress0' . $i),
            ]);
        }
        $pdo->exec("INSERT INTO message_media (owner_user_id,message_id,media_id,created_at) VALUES (1,$mediaLegacyMessageId,1,'now')");

        $backfill = new SharedHistoryBackfill($pdo, new SharedMediaStager($source, $stage));
        $sharedCopy = $backfill->copy(1, 'archive-shared');
        $privateCopy = $backfill->copy(1, 'archive-private');

        $reader = new SharedArchiveReader($pdo, $stage);
        $pageOne = $reader->thread(2, $sharedCopy['conversation_id'], [], null, 2);
        $suite->same(1, $pageOne['conversation']['sms_number_id']);
        $suite->same(['tie-3', 'newer-4'], array_column($pageOne['messages'], 'ns_message_id'));
        $suite->same(1, count($pageOne['messages'][0]['media_files']));
        $suite->true($pageOne['has_older']);
        $pageTwo = $reader->thread(2, $sharedCopy['conversation_id'], [], $pageOne['older_cursor'], 2);
        $suite->same(['tie-1', 'tie-2'], array_column($pageTwo['messages'], 'ns_message_id'));
        $suite->same(false, $pageTwo['has_older']);
        $suite->same($pageOne['messages'], $reader->thread(1, $sharedCopy['conversation_id'], [], null, 2)['messages']);

        $sharedMediaId = $pageOne['messages'][0]['media_files'][0]['id'];
        $privateMediaId = (int) $pdo->query('SELECT id FROM shared_media_archive WHERE legacy_media_id=2')->fetchColumn();
        $suite->same('compress01', $reader->mediaPreview(2, $sharedCopy['conversation_id'], $sharedMediaId)['bytes'] ?? null);
        $download = $reader->mediaDownload(2, $sharedCopy['conversation_id'], $sharedMediaId);
        $suite->same('compress01', $download['bytes'] ?? null);
        $suite->same('shared photo.jpg', $download['filename'] ?? null);
        $suite->throws(static fn () => $reader->mediaDownload(2, $sharedCopy['conversation_id'], $privateMediaId));
        $suite->throws(static fn () => $reader->thread(2, $privateCopy['conversation_id']));
        $suite->throws(static fn () => $reader->thread(3, $sharedCopy['conversation_id']));
        $suite->throws(static fn () => $reader->thread(2, $sharedCopy['conversation_id'], [], 'bad!'));

        // The manifest is not a trusted thumbnail digest: rewriting both the
        // thumbnail and its manifest must never change the returned preview.
        $bundle = $stage . DIRECTORY_SEPARATOR . '1';
        $manifestPath = $bundle . DIRECTORY_SEPARATOR . 'manifest.json';
        $manifestRaw = file_get_contents($manifestPath);
        $manifest = json_decode($manifestRaw, true, 512, JSON_THROW_ON_ERROR);
        file_put_contents($bundle . DIRECTORY_SEPARATOR . 'thumb.jpg', 'forged');
        $manifest['files']['thumb']['size'] = strlen('forged');
        $manifest['files']['thumb']['sha256'] = hash('sha256', 'forged');
        file_put_contents($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));
        $suite->same('compress01', $reader->mediaPreview(2, $sharedCopy['conversation_id'], $sharedMediaId)['bytes'] ?? null);
        // Rewriting compressed bytes AND their manifest hash cannot bypass the DB digest.
        file_put_contents($bundle . DIRECTORY_SEPARATOR . 'compressed.jpg', 'tampered!!');
        $manifest['files']['compressed']['sha256'] = hash('sha256', 'tampered!!');
        file_put_contents($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));
        $suite->same(null, $reader->mediaPreview(2, $sharedCopy['conversation_id'], $sharedMediaId));
        $suite->same(null, $reader->mediaDownload(2, $sharedCopy['conversation_id'], $sharedMediaId));
        $suite->same([], $reader->thread(2, $sharedCopy['conversation_id'], [], null, 2)['messages'][0]['media_files']);
        file_put_contents($bundle . DIRECTORY_SEPARATOR . 'compressed.jpg', 'compress01');
        file_put_contents($manifestPath, $manifestRaw);
        $pdo->exec("UPDATE shared_media_archive SET mime_type='image/png' WHERE id=$sharedMediaId");
        $suite->same(null, $reader->mediaPreview(2, $sharedCopy['conversation_id'], $sharedMediaId));
        $suite->same(null, $reader->mediaDownload(2, $sharedCopy['conversation_id'], $sharedMediaId));
        $suite->same([], $reader->thread(2, $sharedCopy['conversation_id'], [], null, 2)['messages'][0]['media_files']);
        $pdo->exec("UPDATE shared_media_archive SET mime_type='image/jpeg',sha256='not-a-digest' WHERE id=$sharedMediaId");
        $suite->same(null, $reader->mediaPreview(2, $sharedCopy['conversation_id'], $sharedMediaId));
        $suite->same([], $reader->thread(2, $sharedCopy['conversation_id'], [], null, 2)['messages'][0]['media_files']);
        $restoreHash = $pdo->prepare('UPDATE shared_media_archive SET sha256=:hash WHERE id=:id');
        $restoreHash->execute([':hash'=>hash('sha256', 'compress01'), ':id'=>$sharedMediaId]);

        $pdo->exec('DELETE FROM user_numbers WHERE user_id=2 AND sms_number_id=1');
        $suite->throws(static fn () => $reader->thread(2, $sharedCopy['conversation_id']));
        $suite->throws(static fn () => $reader->mediaPreview(2, $sharedCopy['conversation_id'], $sharedMediaId));
        $pdo->exec("INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now'); UPDATE users SET status='disabled' WHERE id=2");
        $suite->throws(static fn () => $reader->thread(2, $sharedCopy['conversation_id']));
        $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
    } finally {
        $remove($root);
    }
});

$suite->run('shared archive local actions require current access and remain transactional', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('shared-action','action@example.invalid','hash','user','active','now','now'),
        ('isolated-action','isolated@example.invalid','hash','user','active','now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (2,1,'now','now'),(3,1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,last_status,created_at,updated_at)
        VALUES (1,1,'action-test','example.invalid','15557654321','unread','now','now')");
    $id = (int) $pdo->lastInsertId();
    $reader = new SharedArchiveReader($pdo);
    $reader->setReadStatus(2, $id, false);
    $suite->same('read', $reader->thread(1, $id)['conversation']['current_status']);
    $reader->moveToFolder(1, $id, 'spam');
    $suite->same('spam', $reader->thread(2, $id, ['folder' => 'spam'])['conversation']['current_folder_key']);
    $reader->moveToFolder(2, $id, 'deleted');
    $suite->same('deleted', $reader->thread(1, $id, ['folder' => 'deleted'])['conversation']['current_folder_key']);
    $suite->same(null, $pdo->query("SELECT local_deleted_at FROM shared_conversations WHERE id=$id")->fetchColumn());
    $suite->throws(static fn () => $reader->moveToFolder(2, $id, 'custom'));
    $suite->throws(static fn () => $reader->setReadStatus(3, $id, true));
    $suite->throws(static fn () => $reader->moveToFolder(3, $id, 'inbox'));
    $pdo->beginTransaction();
    $reader->setReadStatus(2, $id, true);
    $reader->moveToFolder(2, $id, 'inbox');
    $suite->true($pdo->inTransaction());
    $pdo->rollBack();
    $state = $reader->thread(1, $id, ['folder' => 'deleted'])['conversation'];
    $suite->same('read', $state['current_status']);
    $suite->same('deleted', $state['current_folder_key']);
    $pdo->exec('DELETE FROM user_numbers WHERE user_id=2 AND sms_number_id=1');
    $suite->throws(static fn () => $reader->setReadStatus(2, $id, true));
    $pdo->exec("INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now'); UPDATE users SET status='disabled' WHERE id=2");
    $suite->throws(static fn () => $reader->moveToFolder(2, $id, 'inbox'));
    $pdo->exec("UPDATE users SET status='active' WHERE id=2; DELETE FROM provider_identity_memberships WHERE user_id=2 AND identity_id=1");
    $suite->throws(static fn () => $reader->setReadStatus(2, $id, true));
    $pdo->exec("INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at)
        VALUES ('+1 (555) 765-4321','example.invalid','alice','collision',1,'now','now')");
    $suite->throws(static fn () => $reader->moveToFolder(1, $id, 'inbox'));
    $pdo->exec("DELETE FROM sms_numbers WHERE label='collision'; UPDATE shared_conversations SET remote_deleted_at='now' WHERE id=$id");
    $suite->throws(static fn () => $reader->setReadStatus(1, $id, true));
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared archive directory filters access and paginates deterministic boundaries', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('dir-shared','dir-shared@example.invalid','hash','user','active','now','now'),
        ('dir-isolated','dir-isolated@example.invalid','hash','user','active','now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (2,1,'now','now'),(3,1,'now','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES ('15550003333','example.invalid','alice','private',1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,2,'now'),(2,1,'now')");
    $insert = $pdo->prepare("INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,last_timestamp,last_status,folder_key,last_mesg,created_at,updated_at)
        VALUES (1,:number,:session,'example.invalid',:sms,:time,:status,:folder,:text,'now','now')");
    foreach ([
        [1,'one','15557654321','2026-01-02 03:04:05','unread',null,'one'],
        [1,'two','15557654321','2026-01-02T03:04:05','read',null,'two'],
        [1,'three','15557654321','bad timestamp','unread',null,'three'],
        [1,'four','15557654321',null,'read',null,'four'],
        [1,'spam','15557654321','2026-01-03','unread','spam','spam'],
        [2,'private','15550003333','2026-01-04','unread',null,'private'],
        [1,'mismatch','15550009999','2026-01-05','unread',null,'hidden'],
    ] as [$number,$session,$sms,$time,$status,$folder,$text]) {
        $insert->execute([':number'=>$number,':session'=>$session,':sms'=>$sms,':time'=>$time,':status'=>$status,':folder'=>$folder,':text'=>$text]);
    }
    $directory = new SharedArchiveDirectory($pdo);
    $page = $directory->page(2, limit: 2);
    $suite->same(['two','one'], array_column($page['sessions'], 'provider_session_id'));
    $suite->true($page['has_more']);
    $next = $directory->page(2, cursor: $page['next_cursor'], limit: 2);
    $suite->same(['four','three'], array_column($next['sessions'], 'provider_session_id'));
    $suite->same(false, $next['has_more']);
    $suite->same(['one','three'], array_column($directory->page(2, status: 'unread')['sessions'], 'provider_session_id'));
    $suite->same(['spam'], array_column($directory->page(2, folder: 'spam')['sessions'], 'provider_session_id'));
    $suite->same([], $directory->page(2, numberId: 2)['sessions']);
    $suite->same([], $directory->page(3)['sessions']);
    $suite->throws(static fn () => $directory->page(2, cursor: 'bad!'));
    $suite->throws(static fn () => $directory->page(2, folder: 'custom'));
    $pdo->beginTransaction();
    $suite->same(4, count($directory->page(2)['sessions']));
    $suite->true($pdo->inTransaction());
    $pdo->rollBack();
    $pdo->exec("INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at)
        VALUES ('+1 (555) 765-4321','example.invalid','alice','collision',1,'now','now')");
    $suite->same([], $directory->page(2)['sessions']);
    $pdo->exec("DELETE FROM sms_numbers WHERE label='collision'; DELETE FROM user_numbers WHERE user_id=2 AND sms_number_id=1");
    $suite->same([], $directory->page(2)['sessions']);
    $pdo->exec("INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now'); UPDATE users SET status='disabled' WHERE id=2");
    $suite->same([], $directory->page(2)['sessions']);
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared archive directory fails closed at its scan bound', function () use ($suite): void {
    $pdo = phase4Database();
    $insert = $pdo->prepare("INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,last_timestamp,last_status,created_at,updated_at)
        VALUES (1,1,:session,'example.invalid','15550009999','2026-01-02','unread','now','now')");
    for ($i = 0; $i < 1001; $i++) {
        $insert->execute([':session' => 'hidden-' . $i]);
    }
    $directory = new SharedArchiveDirectory($pdo);
    try {
        $directory->page(1);
        throw new RuntimeException('Expected scan limit');
    } catch (HttpException $exception) {
        $suite->same('shared_inbox_scan_limit', $exception->publicCode);
    }
    $suite->same(false, $pdo->inTransaction());
});

$suite->run('shared archive snapshots enforce access, bounds, and a consistent transaction', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('snapshot-shared','snapshot-shared@example.invalid','hash','user','active','now','now'),
        ('snapshot-other','snapshot-other@example.invalid','hash','user','active','now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (2,1,'now','now'),(3,1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,last_status,folder_key,created_at,updated_at)
        VALUES (1,1,'snapshot','example.invalid','15557654321','unread','spam','now','now')");
    $id = (int) $pdo->lastInsertId();
    $insert = $pdo->prepare("INSERT INTO shared_messages (conversation_id,ns_message_id,direction,type,status,text,from_num,to_num,occurred_at,deleted_at,created_at,updated_at)
        VALUES (:conversation,:message,'inbound','sms','received',:text,'15550002222','15557654321',:time,:deleted,'now','now')");
    foreach ([['first','2026-01-02 03:04:05',null],['second','2026-01-02T03:04:05',null],['old','bad',null],['deleted','2026-01-04','now']] as [$message,$time,$deleted]) {
        $insert->execute([':conversation'=>$id,':message'=>$message,':text'=>$message,':time'=>$time,':deleted'=>$deleted]);
    }
    $reader = new SharedArchiveReader($pdo);
    $snapshot = $reader->conversationSnapshot(2, $id);
    $suite->same('spam', $snapshot['conversation']['current_folder_key']);
    $suite->same(['old','first','second'], array_column($snapshot['messages'], 'ns_message_id'));
    $suite->same(false, array_key_exists('media_files', $snapshot['messages'][0]));
    $suite->same($snapshot, $reader->conversationSnapshot(1, $id));
    $suite->throws(static fn () => $reader->conversationSnapshot(3, $id));
    $pdo->beginTransaction();
    $reader->setReadStatus(2, $id, false);
    $suite->same('read', $reader->conversationSnapshot(1, $id)['conversation']['current_status']);
    $suite->true($pdo->inTransaction());
    $pdo->rollBack();
    $suite->same('unread', $reader->conversationSnapshot(1, $id)['conversation']['current_status']);
    $pdo->exec('DELETE FROM user_numbers WHERE user_id=2 AND sms_number_id=1');
    $suite->throws(static fn () => $reader->conversationSnapshot(2, $id));
    $pdo->exec("INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now'); UPDATE users SET status='disabled' WHERE id=2");
    $suite->throws(static fn () => $reader->conversationSnapshot(2, $id));
    $pdo->exec("INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at)
        VALUES ('+1 (555) 765-4321','example.invalid','alice','snapshot collision',1,'now','now')");
    $suite->throws(static fn () => $reader->conversationSnapshot(1, $id));
    $pdo->exec("DELETE FROM sms_numbers WHERE label='snapshot collision'");
    $huge = $pdo->prepare("UPDATE shared_messages SET text=:body WHERE ns_message_id='first'");
    $huge->execute([':body'=>str_repeat('x', 5_242_881)]);
    try {
        $reader->conversationSnapshot(1, $id);
        throw new RuntimeException('Expected byte limit');
    } catch (HttpException $exception) {
        $suite->same('conversation_export_too_large', $exception->publicCode);
    }
    $pdo->exec("UPDATE shared_messages SET text='first' WHERE ns_message_id='first'; UPDATE shared_conversations SET session_name=replace(hex(zeroblob(2621441)),'00','xx') WHERE id=$id");
    $suite->throws(static fn () => $reader->conversationSnapshot(1, $id));
    $pdo->exec("UPDATE shared_conversations SET session_name='', remote_deleted_at='now' WHERE id=$id");
    $suite->throws(static fn () => $reader->conversationSnapshot(1, $id));
    $suite->same(false, $pdo->inTransaction());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared archive snapshot rejects more than five thousand messages', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at)
        VALUES (1,1,'large-snapshot','example.invalid','15557654321','now','now')");
    $id = (int) $pdo->lastInsertId();
    $insert = $pdo->prepare("INSERT INTO shared_messages (conversation_id,ns_message_id,direction,occurred_at,created_at,updated_at)
        VALUES (:conversation,:message,'inbound','2026-01-01','now','now')");
    for ($i = 0; $i < 5001; $i++) {
        $insert->execute([':conversation'=>$id,':message'=>'large-' . $i]);
    }
    $reader = new SharedArchiveReader($pdo);
    try {
        $reader->conversationSnapshot(1, $id);
        throw new RuntimeException('Expected count limit');
    } catch (HttpException $exception) {
        $suite->same('conversation_export_too_large', $exception->publicCode);
    }
    $pdo->exec("UPDATE shared_messages SET deleted_at='now' WHERE ns_message_id='large-0'");
    $suite->same(5000, count($reader->conversationSnapshot(1, $id)['messages']));
});

$suite->run('shared archive exports authorize snapshots and protect CSV cells', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('export-shared','export-shared@example.invalid','hash','user','active','now','now'),
        ('export-other','export-other@example.invalid','hash','user','active','now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (2,1,'now','now'),(3,1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,session_name,folder_key,created_at,updated_at)
        VALUES (1,1,'export-test','example.invalid','15557654321','Example','deleted','now','now')");
    $id = (int) $pdo->lastInsertId();
    $insert = $pdo->prepare("INSERT INTO shared_messages (conversation_id,ns_message_id,direction,type,status,text,from_num,to_num,media_type,media_size,occurred_at,deleted_at,created_at,updated_at)
        VALUES (:conversation,:message,'inbound','mms','received',:body,:from,'15557654321','image/jpeg',123,:time,:deleted,'now','now')");
    $insert->execute([':conversation'=>$id,':message'=>'keep',':body'=>"  =SUM(1,2)\nquoted \"text\"",':from'=>'+15550002222',':time'=>'2026-01-02 03:04:05',':deleted'=>null]);
    $insert->execute([':conversation'=>$id,':message'=>'deleted',':body'=>'secret deleted',':from'=>'15550002222',':time'=>'2026-01-03',':deleted'=>'now']);
    $export = new SharedArchiveExport($pdo);
    $text = $export->export(2, $id, 'text');
    $suite->same('shared-conversation-' . $id . '.txt', $text['filename']);
    $suite->true(str_contains($text['bytes'], 'timezone and provider ordering are not established'));
    $suite->true(str_contains($text['bytes'], '2026-01-02 03:04:05'));
    $suite->true(!str_contains($text['bytes'], 'secret deleted'));
    $suite->true(!str_contains($text['bytes'], '/app/media/'));
    $csv = $export->export(2, $id, 'csv');
    $suite->same('text/csv; charset=utf-8', $csv['content_type']);
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, $csv['bytes']); rewind($stream);
    $suite->same(['stored_timestamp','direction','type','status','from','to','text','media_type','media_size_bytes'], fgetcsv($stream, 0, ',', '"', ''));
    $row = fgetcsv($stream, 0, ',', '"', '');
    fclose($stream);
    $suite->same("'+15550002222", $row[4]);
    $suite->same("'  =SUM(1,2)\nquoted \"text\"", $row[6]);
    $suite->same('2026-01-02 03:04:05', $row[0]);
    $update = $pdo->prepare("UPDATE shared_messages SET text=:body WHERE ns_message_id='keep'");
    $update->execute([':body'=>"\xef\xbb\xbf=1+1"]);
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, $export->export(2, $id, 'csv')['bytes']); rewind($stream);
    fgetcsv($stream, 0, ',', '"', '');
    $row = fgetcsv($stream, 0, ',', '"', ''); fclose($stream);
    $suite->same("'\xef\xbb\xbf=1+1", $row[6]);
    $suite->throws(static fn () => $export->export(3, $id, 'csv'));
    $suite->throws(static fn () => $export->export(2, $id, 'pdf'));
    $pdo->exec('DELETE FROM user_numbers WHERE user_id=2 AND sms_number_id=1');
    $suite->throws(static fn () => $export->export(2, $id, 'text'));
    $pdo->exec("UPDATE users SET status='disabled' WHERE id=1");
    $suite->throws(static fn () => $export->export(1, $id, 'csv'));
});

$suite->run('shared archive exports bound output and reject invalid CSV encoding', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at)
        VALUES (1,1,'export-bounds','example.invalid','15557654321','now','now')");
    $id = (int) $pdo->lastInsertId();
    $insert = $pdo->prepare("INSERT INTO shared_messages (conversation_id,ns_message_id,direction,text,occurred_at,created_at,updated_at)
        VALUES (:conversation,'bound-message','inbound',:body,'naive','now','now')");
    $insert->execute([':conversation'=>$id,':body'=>"\xff"]);
    $export = new SharedArchiveExport($pdo);
    try {
        $export->export(1, $id, 'csv');
        throw new RuntimeException('Expected encoding failure');
    } catch (HttpException $exception) {
        $suite->same('conversation_export_invalid_text', $exception->publicCode);
    }
    $suite->true(str_contains($export->export(1, $id, 'text')['bytes'], '\\ufffd') || str_contains($export->export(1, $id, 'text')['bytes'], "\xef\xbf\xbd"));
    $update = $pdo->prepare("UPDATE shared_messages SET text=:body WHERE ns_message_id='bound-message'");
    $update->execute([':body'=>str_repeat("\x01", 2_200_000)]);
    try {
        $export->export(1, $id, 'text');
        throw new RuntimeException('Expected output limit');
    } catch (HttpException $exception) {
        $suite->same('conversation_export_too_large', $exception->publicCode);
    }
    $update->execute([':body'=>str_repeat('x', 5_242_881)]);
    $suite->throws(static fn () => $export->export(1, $id, 'csv'));
});

$suite->run('shared archive notification eligibility rechecks current recipient access', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('notify-shared','notify-shared@example.invalid','hash','user','active','now','now'),
        ('notify-unassigned','notify-other@example.invalid','hash','user','active','now','now'),
        ('notify-invalid','invalid','hash','user','active','now','now'),
        ('notify-off','notify-off@example.invalid','hash','user','active','now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES
        (2,1,'now','now'),(3,1,'now','now'),(4,1,'now','now'),(5,1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now'),(4,1,'now'),(5,1,'now');
        INSERT INTO notification_preferences (owner_user_id,email_enabled,created_at,updated_at) VALUES
        (1,1,'now','now'),(2,1,'now','now'),(3,1,'now','now'),(4,1,'now','now'),(5,0,'now','now');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at)
        VALUES (1,1,'notify-archive','example.invalid','15557654321','now','now')");
    $conversation = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO shared_messages (conversation_id,ns_message_id,direction,occurred_at,created_at,updated_at)
        VALUES ($conversation,'notify-archive-inbound','inbound','now','now','now'),
               ($conversation,'notify-archive-outbound','outbound','now','now','now')");
    $message = (int) $pdo->query("SELECT id FROM shared_messages WHERE ns_message_id='notify-archive-inbound'")->fetchColumn();
    $outbound = (int) $pdo->query("SELECT id FROM shared_messages WHERE ns_message_id='notify-archive-outbound'")->fetchColumn();
    $eligibility = new SharedArchiveNotificationEligibility($pdo);
    $expected = [['user_id'=>1,'email'=>'outbound-owner@example.invalid'],['user_id'=>2,'email'=>'notify-shared@example.invalid']];
    $suite->same($expected, $eligibility->recipients($message));
    $suite->same($expected, $eligibility->recipients($message));
    $suite->same($expected[1], $eligibility->recipient($message, 2));
    $suite->same(null, $eligibility->recipient($message, 3));
    $suite->same(null, $eligibility->recipient($message, 0));
    $suite->same([], $eligibility->recipients($outbound));
    $suite->same([], $eligibility->recipients(0));
    $pdo->beginTransaction();
    $pdo->exec('UPDATE notification_preferences SET email_enabled=0 WHERE owner_user_id=2');
    $suite->same(null, $eligibility->recipient($message, 2));
    $suite->true($pdo->inTransaction());
    $pdo->rollBack();
    $suite->same($expected[1], $eligibility->recipient($message, 2));
    $pdo->exec('DELETE FROM user_numbers WHERE user_id=2 AND sms_number_id=1');
    $suite->same(null, $eligibility->recipient($message, 2));
    $pdo->exec("INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now'); DELETE FROM provider_identity_memberships WHERE user_id=2 AND identity_id=1");
    $suite->same(null, $eligibility->recipient($message, 2));
    $pdo->exec("INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (2,1,'now','now'); UPDATE users SET status='disabled' WHERE id=2");
    $suite->same(null, $eligibility->recipient($message, 2));
    $pdo->exec("UPDATE users SET status='active',email='changed@example.invalid' WHERE id=2");
    $suite->same(['user_id'=>2,'email'=>'changed@example.invalid'], $eligibility->recipient($message, 2));
    $pdo->exec("INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at)
        VALUES ('+1 (555) 765-4321','example.invalid','alice','notify collision',1,'now','now')");
    $suite->same([], $eligibility->recipients($message));
    $pdo->exec("DELETE FROM sms_numbers WHERE label='notify collision'; UPDATE sms_numbers SET active=0 WHERE id=1");
    $suite->same(['user_id'=>2,'email'=>'changed@example.invalid'], $eligibility->recipient($message, 2)); // view eligibility permits inactive numbers
    $pdo->exec("UPDATE sms_numbers SET active=1 WHERE id=1; UPDATE shared_conversations SET smsani='15550009999' WHERE id=$conversation");
    $suite->same([], $eligibility->recipients($message));
    $pdo->exec("UPDATE shared_conversations SET smsani='15557654321' WHERE id=$conversation; UPDATE shared_messages SET deleted_at='now' WHERE id=$message");
    $suite->same([], $eligibility->recipients($message));
    $pdo->exec("UPDATE shared_messages SET deleted_at=NULL WHERE id=$message; UPDATE shared_conversations SET local_deleted_at='now' WHERE id=$conversation");
    $suite->same([], $eligibility->recipients($message));
    $pdo->exec("UPDATE shared_conversations SET local_deleted_at=NULL, remote_deleted_at='now' WHERE id=$conversation");
    $suite->same([], $eligibility->recipients($message));
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM smtp_notifications')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shared_notification_archive')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared archive notification eligibility rejects oversized candidate lists', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at)
        VALUES (1,1,'notify-cap','example.invalid','15557654321','now','now')");
    $conversation = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO shared_messages (conversation_id,ns_message_id,direction,occurred_at,created_at,updated_at)
        VALUES ($conversation,'notify-cap-message','inbound','now','now','now')");
    $message = (int) $pdo->lastInsertId();
    $insert = $pdo->prepare("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at)
        VALUES (:username,:email,'hash','user','active','now','now')");
    $membership = $pdo->prepare("INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (:id,1,'now','now')");
    $number = $pdo->prepare("INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (:id,1,'now')");
    $preference = $pdo->prepare("INSERT INTO notification_preferences (owner_user_id,email_enabled,created_at,updated_at) VALUES (:id,1,'now','now')");
    for ($i = 0; $i < 1001; $i++) {
        $insert->execute([':username'=>'notify-cap-'.$i,':email'=>'notify-cap-'.$i.'@example.invalid']);
        $id = (int) $pdo->lastInsertId();
        $membership->execute([':id'=>$id]); $number->execute([':id'=>$id]); $preference->execute([':id'=>$id]);
    }
    $eligibility = new SharedArchiveNotificationEligibility($pdo);
    try {
        $eligibility->recipients($message);
        throw new RuntimeException('Expected candidate limit');
    } catch (HttpException $exception) {
        $suite->same('shared_notification_candidate_limit', $exception->publicCode);
    }
    $suite->same(false, $pdo->inTransaction());
    $suite->same(['user_id'=>2,'email'=>'notify-cap-0@example.invalid'], $eligibility->recipient($message, 2));
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM smtp_notifications')->fetchColumn());
});

$suite->run('shared archive reply sender resolves only an active assigned matching identity', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('reply-shared','reply-shared@example.invalid','hash','user','active','now','now'),
        ('reply-isolated','reply-isolated@example.invalid','hash','user','active','now','now');
        INSERT INTO provider_identities (ns_user,ns_domain,created_at) VALUES ('bob','example.invalid','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES
        (2,1,'now','now'),(2,2,'now','now'),(3,2,'now','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES
        ('15550003333','example.invalid','alice','private',1,'now','now'),
        ('15550004444','example.invalid','bob','second identity',1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,2,'now'),(2,1,'now'),(2,3,'now'),(3,3,'now');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,folder_key,created_at,updated_at) VALUES
        (1,1,'reply-shared','example.invalid','+1 (555) 765-4321','spam','now','now'),
        (1,2,'reply-private','example.invalid','15550003333',NULL,'now','now'),
        (2,3,'reply-second','example.invalid','15550004444',NULL,'now','now')");
    $resolver = new SharedArchiveReplySender($pdo);
    $expected = ['id'=>1,'identity_id'=>1,'ns_number'=>'15557654321','ns_domain'=>'example.invalid','owner_ns_user'=>'alice','label'=>'Support'];
    $suite->same($expected, $resolver->resolve(1,1,1));
    $suite->same($expected, $resolver->resolve(2,1,1));
    $suite->same(['id'=>3,'identity_id'=>2,'ns_number'=>'15550004444','ns_domain'=>'example.invalid','owner_ns_user'=>'bob','label'=>'second identity'], $resolver->resolve(2,3,3));
    $suite->same(null, $resolver->resolve(2,1,3));
    $suite->same(null, $resolver->resolve(2,2,2));
    $suite->same(null, $resolver->resolve(3,1,1));
    $suite->same(null, $resolver->resolve(0,1,1));
    $suite->same(null, $resolver->resolve(1,0,1));
    $suite->same(null, $resolver->resolve(1,1,0));
    $pdo->beginTransaction();
    $pdo->exec('UPDATE sms_numbers SET active=0 WHERE id=1');
    $suite->same(null, $resolver->resolve(2,1,1));
    $suite->true($pdo->inTransaction());
    $pdo->rollBack();
    $suite->same($expected, $resolver->resolve(2,1,1));
    $pdo->exec('DELETE FROM user_numbers WHERE user_id=2 AND sms_number_id=1');
    $suite->same(null, $resolver->resolve(2,1,1));
    $pdo->exec("INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now'); DELETE FROM provider_identity_memberships WHERE user_id=2 AND identity_id=1");
    $suite->same(null, $resolver->resolve(2,1,1));
    $pdo->exec("INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (2,1,'now','now'); UPDATE users SET status='disabled' WHERE id=2");
    $suite->same(null, $resolver->resolve(2,1,1));
    $pdo->exec("UPDATE users SET status='active' WHERE id=2; UPDATE shared_conversations SET smsani='15550009999' WHERE id=1");
    $suite->same(null, $resolver->resolve(2,1,1));
    $pdo->exec("UPDATE shared_conversations SET smsani='15557654321' WHERE id=1;
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at)
        VALUES ('+1 (555) 765-4321','example.invalid','alice','reply collision',1,'now','now')");
    $suite->same(null, $resolver->resolve(2,1,1));
    $pdo->exec("DELETE FROM sms_numbers WHERE label='reply collision'; UPDATE shared_conversations SET local_deleted_at='now' WHERE id=1");
    $suite->same(null, $resolver->resolve(2,1,1));
    $pdo->exec("UPDATE shared_conversations SET local_deleted_at=NULL,remote_deleted_at='now' WHERE id=1");
    $suite->same(null, $resolver->resolve(2,1,1));
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shared_messages')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shared_scheduled_archive')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared archive message cursors preserve malformed timestamp bytes and reject oversized boundaries', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at)
        VALUES (1,1,'cursor-test','example.invalid','15557654321','now','now')");
    $id = (int) $pdo->lastInsertId();
    $insert = $pdo->prepare("INSERT INTO shared_messages (conversation_id,ns_message_id,direction,occurred_at,created_at,updated_at)
        VALUES (:conversation,:message,'inbound',:time,'now','now')");
    foreach ([['iso','2026-01-02T03:04:05'],['space','2026-01-02 03:04:05'],['long',str_repeat('z',100)],
              ['binary',"\xffbad"],['bad1','bad'],['bad2','bad'],['empty','']] as [$name,$time]) {
        $insert->execute([':conversation'=>$id,':message'=>$name,':time'=>$time]);
    }
    $expected = $pdo->query("SELECT ns_message_id FROM shared_messages WHERE conversation_id=$id
        ORDER BY COALESCE(julianday(occurred_at),-1) DESC,
            CASE WHEN julianday(occurred_at) IS NULL THEN occurred_at ELSE '' END DESC, id DESC")->fetchAll(PDO::FETCH_COLUMN);
    $reader = new SharedArchiveReader($pdo);
    $actual = [];
    $cursor = null;
    do {
        $page = $reader->thread(1, $id, [], $cursor, 1);
        foreach ($page['messages'] as $row) $actual[] = $row['ns_message_id'];
        $cursor = $page['older_cursor'];
    } while ($page['has_older']);
    $suite->same($expected, $actual);
    $suite->same(7, count($actual));
    // Old UTF-8 cursor format remains usable.
    $spaceId = (int) $pdo->query("SELECT id FROM shared_messages WHERE ns_message_id='space'")->fetchColumn();
    $legacy = rtrim(strtr(base64_encode(json_encode(['timestamp'=>'2026-01-02 03:04:05','id'=>$spaceId], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    $suite->same('iso', $reader->thread(1, $id, [], $legacy, 1)['messages'][0]['ns_message_id']);
    $bad = rtrim(strtr(base64_encode(json_encode(['timestamp_b64'=>'***','id'=>1], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    try {
        $reader->thread(1, $id, [], $bad, 1);
        throw new RuntimeException('Expected invalid cursor');
    } catch (HttpException $exception) {
        $suite->same('invalid_cursor', $exception->publicCode);
    }
    $pdo->exec('DELETE FROM shared_messages WHERE conversation_id=' . $id);
    $insert->execute([':conversation'=>$id,':message'=>'max-size',':time'=>str_repeat('z',256)]);
    $insert->execute([':conversation'=>$id,':message'=>'smaller',':time'=>'a']);
    $first = $reader->thread(1, $id, [], null, 1);
    $suite->same('smaller', $reader->thread(1, $id, [], $first['older_cursor'], 1)['messages'][0]['ns_message_id']);
    $pdo->exec('DELETE FROM shared_messages WHERE conversation_id=' . $id);
    $insert->execute([':conversation'=>$id,':message'=>'oversized',':time'=>str_repeat('z',257)]);
    $insert->execute([':conversation'=>$id,':message'=>'older',':time'=>'a']);
    try {
        $reader->thread(1, $id, [], null, 1);
        throw new RuntimeException('Expected unpageable timestamp');
    } catch (HttpException $exception) {
        $suite->same('shared_inbox_invalid_timestamp', $exception->publicCode);
    }
    $suite->same(false, $pdo->inTransaction());
});

$suite->run('shared archive notification preview is bounded and rechecks the recipient', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('preview-shared','preview-shared@example.invalid','hash','user','active','now','now'),
        ('preview-unassigned','preview-unassigned@example.invalid','hash','user','active','now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (2,1,'now','now'),(3,1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now');
        INSERT INTO notification_preferences (owner_user_id,email_enabled,created_at,updated_at) VALUES
            (1,1,'now','now'),(2,1,'now','now'),(3,1,'now','now');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at)
        VALUES (1,1,'preview-test','example.invalid','15557654321','now','now')");
    $conversation = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO shared_messages (conversation_id,ns_message_id,direction,type,text,from_num,to_num,occurred_at,created_at,updated_at) VALUES
        ($conversation,'preview-old','inbound','sms','prior private text','15550002222','15557654321','2026-01-02 03:04:05','now','now'),
        ($conversation,'preview-event','inbound','sms','triggering text','15550002222','15557654321','2026-01-02 03:04:05','now','now'),
        ($conversation,'preview-outbound','outbound','sms','sent','15557654321','15550002222','2026-01-02 03:04:05','now','now')");
    $event = (int) $pdo->query("SELECT id FROM shared_messages WHERE ns_message_id='preview-event'")->fetchColumn();
    $outbound = (int) $pdo->query("SELECT id FROM shared_messages WHERE ns_message_id='preview-outbound'")->fetchColumn();
    $preview = new SharedArchiveNotificationPreview($pdo);
    $expectedMessage = ['id'=>$event,'conversation_id'=>$conversation,'type'=>'sms','text'=>'triggering text',
        'from_num'=>'15550002222','to_num'=>'15557654321','occurred_at'=>'2026-01-02 03:04:05'];
    $suite->same(['recipient'=>['user_id'=>1,'email'=>'outbound-owner@example.invalid'],'message'=>$expectedMessage], $preview->forRecipient($event,1));
    $suite->same(['recipient'=>['user_id'=>2,'email'=>'preview-shared@example.invalid'],'message'=>$expectedMessage], $preview->forRecipient($event,2));
    $suite->same(null, $preview->forRecipient($event,3));
    $suite->same(null, $preview->forRecipient($outbound,1));
    $suite->same(null, $preview->forRecipient(0,1));
    $suite->same(null, $preview->forRecipient($event,0));
    $pdo->beginTransaction();
    $pdo->exec('UPDATE notification_preferences SET email_enabled=0 WHERE owner_user_id=2');
    $suite->same(null, $preview->forRecipient($event,2));
    $suite->true($pdo->inTransaction());
    $pdo->rollBack();
    $suite->same($expectedMessage, $preview->forRecipient($event,2)['message']);
    $pdo->exec('DELETE FROM user_numbers WHERE user_id=2 AND sms_number_id=1');
    $suite->same(null, $preview->forRecipient($event,2));
    $pdo->exec("INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now'); UPDATE users SET status='disabled' WHERE id=2");
    $suite->same(null, $preview->forRecipient($event,2));
    $pdo->exec("UPDATE users SET status='active',email='bad' WHERE id=2");
    $suite->same(null, $preview->forRecipient($event,2));
    $pdo->exec("UPDATE users SET email='preview-shared@example.invalid' WHERE id=2; DELETE FROM provider_identity_memberships WHERE user_id=2 AND identity_id=1");
    $suite->same(null, $preview->forRecipient($event,2));
    $pdo->exec("UPDATE shared_conversations SET smsani='15550009999' WHERE id=$conversation");
    $suite->same(null, $preview->forRecipient($event,1));
    $pdo->exec("UPDATE shared_conversations SET smsani='15557654321' WHERE id=$conversation; UPDATE shared_messages SET text=replace(hex(zeroblob(4097)),'00','xx') WHERE id=$event");
    $suite->same(null, $preview->forRecipient($event,2)); // no size leak to an ineligible recipient
    try {
        $preview->forRecipient($event,1);
        throw new RuntimeException('Expected preview size limit');
    } catch (HttpException $exception) {
        $suite->same('shared_notification_preview_too_large', $exception->publicCode);
    }
    $suite->same(false, $pdo->inTransaction());
    $pdo->exec("UPDATE shared_messages SET text='triggering text',deleted_at='now' WHERE id=$event");
    $suite->same(null, $preview->forRecipient($event,1));
    $pdo->exec("UPDATE shared_messages SET deleted_at=NULL WHERE id=$event; UPDATE shared_conversations SET local_deleted_at='now' WHERE id=$conversation");
    $suite->same(null, $preview->forRecipient($event,1));
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM smtp_notifications')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shared_notification_archive')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared archive search matches visible nondeleted content without wildcard expansion', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('search-shared','search-shared@example.invalid','hash','user','active','now','now'),
        ('search-other','search-other@example.invalid','hash','user','active','now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (2,1,'now','now'),(3,1,'now','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES ('15550003333','example.invalid','alice','private',1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,2,'now'),(2,1,'now');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,remote,session_name,participants,last_timestamp,last_status,folder_key,last_mesg,created_at,updated_at) VALUES
        (1,1,'search-a','example.invalid','15557654321','15550001111','Alpha','Person One','2026-01-01','unread',NULL,'cached-only-needle','now','now'),
        (1,1,'search-b','example.invalid','15557654321','15550002222','Beta','Person Two','2026-01-01','read',NULL,'','now','now'),
        (1,1,'search-spam','example.invalid','15557654321','15550003333','Spam','Other','2026-01-02','unread','spam','','now','now'),
        (1,2,'search-private','example.invalid','15550003333','15550004444','Private','Other','2026-01-03','unread',NULL,'','now','now'),
        (1,1,'search-mismatch','example.invalid','15550009999','15550005555','Mismatch','Other','2026-01-04','unread',NULL,'','now','now');
        INSERT INTO shared_messages (conversation_id,ns_message_id,direction,text,occurred_at,deleted_at,created_at,updated_at) VALUES
        (1,'search-msg-a','inbound','Needle literal %_ marker','now',NULL,'now','now'),
        (2,'search-msg-b','outbound','needle second','now',NULL,'now','now'),
        (2,'search-msg-deleted','inbound','deleted-secret','now','now','now','now'),
        (3,'search-msg-spam','inbound','needle spam','now',NULL,'now','now'),
        (4,'search-msg-private','inbound','needle private','now',NULL,'now','now'),
        (5,'search-msg-mismatch','inbound','needle mismatch','now',NULL,'now','now')");
    $directory = new SharedArchiveDirectory($pdo);
    $first = $directory->page(2, limit: 1, search: '  NEEDLE  ');
    $suite->same(['search-b'], array_column($first['sessions'], 'provider_session_id'));
    $suite->true($first['has_more']);
    $second = $directory->page(2, cursor: $first['next_cursor'], limit: 1, search: 'needle');
    $suite->same(['search-a'], array_column($second['sessions'], 'provider_session_id'));
    $suite->same(false, $second['has_more']);
    $suite->same(['search-a'], array_column($directory->page(2, search: '%_')['sessions'], 'provider_session_id'));
    $suite->same([], $directory->page(2, search: 'deleted-secret')['sessions']);
    $suite->same([], $directory->page(2, search: 'cached-only-needle')['sessions']);
    $suite->same(['search-a'], array_column($directory->page(2, search: 'ALPHA')['sessions'], 'provider_session_id'));
    $suite->same(['search-b'], array_column($directory->page(2, search: 'person two')['sessions'], 'provider_session_id'));
    $suite->same(['search-a'], array_column($directory->page(2, search: '15550001111')['sessions'], 'provider_session_id'));
    $suite->same(['search-a'], array_column($directory->page(2, status: 'unread', search: 'needle')['sessions'], 'provider_session_id'));
    $suite->same(['search-spam'], array_column($directory->page(2, folder: 'spam', search: 'needle')['sessions'], 'provider_session_id'));
    $suite->same([], $directory->page(2, numberId: 2, search: 'needle')['sessions']);
    $suite->same([], $directory->page(3, search: 'needle')['sessions']);
    $suite->throws(static fn () => $directory->page(2, search: str_repeat('x',201)));
    $suite->throws(static fn () => $directory->page(2, search: "a\0b"));
    $suite->throws(static fn () => $directory->page(2, search: "\xff"));
    $pdo->exec("INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at)
        VALUES ('+1 (555) 765-4321','example.invalid','alice','search collision',1,'now','now')");
    $suite->same([], $directory->page(2, search: 'needle')['sessions']);
    $pdo->exec("DELETE FROM sms_numbers WHERE label='search collision'; DELETE FROM user_numbers WHERE user_id=2 AND sms_number_id=1");
    $suite->same([], $directory->page(2, search: 'needle')['sessions']);
    $pdo->exec("INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now'); UPDATE users SET status='disabled' WHERE id=2");
    $suite->same([], $directory->page(2, search: 'needle')['sessions']);
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared archive directory previews exclude deleted message content', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('preview-dir-shared','preview-dir@example.invalid','hash','user','active','now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (2,1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,last_timestamp,last_mesg,last_mesg_type,last_mesg_media_type,last_mesg_media_size,created_at,updated_at)
        VALUES (1,1,'preview-dir','example.invalid','15557654321','2026-01-02 00:00:00','cached secret','mms','cached/type',99,'now','now');
        INSERT INTO shared_messages (conversation_id,ns_message_id,direction,type,text,media_type,media_size,occurred_at,deleted_at,created_at,updated_at) VALUES
        (1,'preview-old','inbound','sms','older visible','',0,'2026-01-01 00:00:00',NULL,'now','now'),
        (1,'preview-tie-a','inbound','sms','tie a','',0,'2026-01-02 00:00:00',NULL,'now','now'),
        (1,'preview-tie-b','inbound','mms','tie b','image/jpeg',10,'2026-01-02T00:00:00',NULL,'now','now'),
        (1,'preview-deleted','inbound','mms','deleted secret','image/jpeg',999,'2026-01-03 00:00:00','now','now','now')");
    $directory = new SharedArchiveDirectory($pdo);
    $page = $directory->page(2);
    $suite->same(1, count($page['sessions']));
    $row = $page['sessions'][0];
    $suite->same('tie b', $row['last_mesg']);
    $suite->same('mms', $row['last_mesg_type']);
    $suite->same('image/jpeg', $row['last_mesg_media_type']);
    $suite->same(10, (int) $row['last_mesg_media_size']);
    $suite->same([], $directory->page(2, search: 'deleted secret')['sessions']);
    $pdo->exec("UPDATE shared_messages SET deleted_at='now' WHERE ns_message_id='preview-tie-b'");
    $suite->same('tie a', $directory->page(2)['sessions'][0]['last_mesg']);
    $pdo->exec("UPDATE shared_messages SET deleted_at='now' WHERE ns_message_id='preview-tie-a'");
    $suite->same('older visible', $directory->page(2)['sessions'][0]['last_mesg']);
    $pdo->exec("UPDATE shared_messages SET deleted_at='now' WHERE ns_message_id='preview-old'");
    $row = $directory->page(2)['sessions'][0];
    $suite->same('', $row['last_mesg']);
    $suite->same('', $row['last_mesg_type']);
    $suite->same('', $row['last_mesg_media_type']);
    $suite->same(0, (int) $row['last_mesg_media_size']);
    $pdo->exec('DELETE FROM user_numbers WHERE user_id=2 AND sms_number_id=1');
    $suite->same([], $directory->page(2)['sessions']);
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared archive directory cursors preserve timestamp bytes and bind the filter context', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('cursor-dir-shared','cursor-dir@example.invalid','hash','user','active','now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (2,1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now')");
    $insert = $pdo->prepare("INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,last_timestamp,last_status,session_name,created_at,updated_at)
        VALUES (1,1,:session,'example.invalid','15557654321',:time,'unread','matching','now','now')");
    $insert->execute([':session'=>'older-invalid',':time'=>"\xffbad"]);
    $insert->execute([':session'=>'newer-control',':time'=>str_repeat("\x01",256)]);
    $directory = new SharedArchiveDirectory($pdo);
    $first = $directory->page(2, limit: 1, search: ' Matching ');
    $suite->same(['newer-control'], array_column($first['sessions'], 'provider_session_id'));
    $suite->true($first['has_more']);
    $next = $directory->page(2, cursor: $first['next_cursor'], limit: 1, search: 'matching');
    $suite->same(['older-invalid'], array_column($next['sessions'], 'provider_session_id'));
    $suite->same(false, $next['has_more']);
    $suite->throws(static fn () => $directory->page(1, cursor: $first['next_cursor'], search: 'matching'));
    $suite->throws(static fn () => $directory->page(2, folder: 'spam', cursor: $first['next_cursor'], search: 'matching'));
    $suite->throws(static fn () => $directory->page(2, status: 'unread', cursor: $first['next_cursor'], search: 'matching'));
    $suite->throws(static fn () => $directory->page(2, numberId: 1, cursor: $first['next_cursor'], search: 'matching'));
    $suite->throws(static fn () => $directory->page(2, cursor: $first['next_cursor'], search: 'different'));
    $old = rtrim(strtr(base64_encode(json_encode(['timestamp'=>'bad','id'=>1], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    $suite->throws(static fn () => $directory->page(2, cursor: $old, search: 'matching'));
    $pdo->exec('DELETE FROM user_numbers WHERE user_id=2 AND sms_number_id=1');
    $suite->same([], $directory->page(2, cursor: $first['next_cursor'], search: 'matching')['sessions']);
    $pdo->exec("UPDATE shared_conversations SET last_timestamp='normal' WHERE provider_session_id='older-invalid'");
    $update = $pdo->prepare("UPDATE shared_conversations SET last_timestamp=:time WHERE provider_session_id='newer-control'");
    $update->execute([':time'=>str_repeat('z',257)]);
    try {
        $directory->page(1, limit: 1);
        throw new RuntimeException('Expected timestamp size error');
    } catch (HttpException $exception) {
        $suite->same('shared_inbox_invalid_timestamp', $exception->publicCode);
    }
    $suite->same(false, $pdo->inTransaction());
});

$suite->run('shared archive message cursors detect context changes without granting access', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('thread-cursor-shared','thread-cursor@example.invalid','hash','user','active','now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (2,1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,last_status,created_at,updated_at) VALUES
        (1,1,'thread-cursor-a','example.invalid','15557654321','unread','now','now'),
        (1,1,'thread-cursor-b','example.invalid','15557654321','unread','now','now');
        INSERT INTO shared_messages (conversation_id,ns_message_id,direction,occurred_at,created_at,updated_at) VALUES
        (1,'thread-cursor-first','inbound','2026-01-01','now','now'),
        (1,'thread-cursor-second','inbound','2026-01-02','now','now'),
        (2,'thread-cursor-other','inbound','2026-01-03','now','now')");
    $reader = new SharedArchiveReader($pdo);
    $first = $reader->thread(2, 1, limit: 1);
    $suite->same('thread-cursor-second', $first['messages'][0]['ns_message_id']);
    $suite->same('thread-cursor-first', $reader->thread(2, 1, cursor: $first['older_cursor'], limit: 1)['messages'][0]['ns_message_id']);
    $suite->throws(static fn () => $reader->thread(1, 1, cursor: $first['older_cursor']));
    $suite->throws(static fn () => $reader->thread(2, 2, cursor: $first['older_cursor']));
    $suite->throws(static fn () => $reader->thread(2, 1, filters: ['folder'=>'spam'], cursor: $first['older_cursor']));
    $suite->throws(static fn () => $reader->thread(2, 1, filters: ['status'=>'unread'], cursor: $first['older_cursor']));
    // Both previously issued cursor representations remain usable.
    $secondId = (int) $pdo->query("SELECT id FROM shared_messages WHERE ns_message_id='thread-cursor-second'")->fetchColumn();
    foreach ([['timestamp'=>'2026-01-02','id'=>$secondId], ['timestamp_b64'=>base64_encode('2026-01-02'),'id'=>$secondId]] as $data) {
        $legacy = rtrim(strtr(base64_encode(json_encode($data, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $suite->same('thread-cursor-first', $reader->thread(2, 1, cursor: $legacy, limit: 1)['messages'][0]['ns_message_id']);
    }
    $invalid = rtrim(strtr(base64_encode(json_encode(['v'=>2,'timestamp_b64'=>base64_encode('2026-01-02'),'id'=>$secondId], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    $suite->throws(static fn () => $reader->thread(2, 1, cursor: $invalid));
    $pdo->exec('DELETE FROM user_numbers WHERE user_id=2 AND sms_number_id=1');
    $suite->throws(static fn () => $reader->thread(2, 1, cursor: $first['older_cursor']));
    $suite->same(false, $pdo->inTransaction());
});

$suite->run('shared archive readiness reports aggregate reader limits without writes', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,last_timestamp,folder_key,created_at,updated_at) VALUES
        (1,1,'check-a','example.invalid','15557654321',NULL,'custom','now','now'),
        (1,1,'check-b','example.invalid','15557654321',NULL,NULL,'now','now'),
        (1,1,'check-hidden','example.invalid','15557654321','bad',NULL,'now','now');
        UPDATE shared_conversations SET local_deleted_at='now' WHERE provider_session_id='check-hidden'");
    $change = $pdo->prepare("UPDATE shared_conversations SET last_timestamp=:timestamp WHERE provider_session_id='check-a'");
    $change->execute([':timestamp'=>str_repeat('z',257)]);
    $insert = $pdo->prepare("INSERT INTO shared_messages (conversation_id,ns_message_id,direction,text,occurred_at,deleted_at,created_at,updated_at)
        VALUES (:conversation,:message,'inbound',:body,:time,:deleted,'now','now')");
    $insert->execute([':conversation'=>1,':message'=>'check-long',':body'=>str_repeat('x',9000),':time'=>str_repeat('z',257),':deleted'=>null]);
    $insert->execute([':conversation'=>1,':message'=>'check-bad',':body'=>'small',':time'=>'bad',':deleted'=>null]);
    $insert->execute([':conversation'=>1,':message'=>'check-deleted',':body'=>str_repeat('y',9000),':time'=>'bad',':deleted'=>'now']);
    $insert->execute([':conversation'=>3,':message'=>'check-hidden-message',':body'=>'hidden',':time'=>'bad',':deleted'=>null]);
    for ($i=0; $i<5001; $i++) {
        $insert->execute([':conversation'=>2,':message'=>'check-many-'.$i,':body'=>$i===0 ? str_repeat('x',5_242_881) : '',':time'=>'2026-01-01T00:00:00Z',':deleted'=>null]);
    }
    $before = (int) $pdo->query('SELECT total_changes()')->fetchColumn();
    $pdo->exec('PRAGMA query_only=ON');
    $pdo->beginTransaction();
    $result = (new SharedArchiveReadiness($pdo))->inspect();
    $suite->true($pdo->inTransaction());
    $pdo->commit();
    $suite->same([
        'archive_conversations'=>3, 'visible_conversations'=>2, 'hidden_conversations'=>1,
        'visible_missing_conversation_timestamps'=>1, 'visible_unparseable_conversation_timestamps'=>1,
        'visible_oversized_conversation_timestamps'=>1, 'visible_nonstandard_folders'=>1,
        'visible_messages'=>5003, 'visible_unparseable_message_timestamps'=>2, 'visible_oversized_message_timestamps'=>1,
        'visible_inbound_preview_over_bytes'=>2, 'visible_snapshots_over_message_limit'=>1, 'visible_snapshots_over_byte_limit'=>1,
    ], $result);
    $suite->same($before, (int) $pdo->query('SELECT total_changes()')->fetchColumn());
    $suite->true(!str_contains(json_encode($result, JSON_THROW_ON_ERROR), 'check-a'));
    $suite->true(!str_contains(json_encode($result, JSON_THROW_ON_ERROR), 'check-hidden-message'));
});

$suite->run('shared archive readiness treats empty archives as vacuous and checks exact preview byte limits', function () use ($suite): void {
    $pdo = phase4Database();
    $check = new SharedArchiveReadiness($pdo);
    $empty = $check->inspect();
    $suite->same(0, $empty['archive_conversations']);
    $suite->same(0, $empty['visible_messages']);
    $suite->same(0, $empty['visible_snapshots_over_byte_limit']);
    $pdo->exec("INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at)
        VALUES (1,1,'preview-bound','example.invalid','15557654321','now','now')");
    $insert = $pdo->prepare("INSERT INTO shared_messages (conversation_id,ns_message_id,direction,type,text,occurred_at,created_at,updated_at)
        VALUES (1,:id,'inbound','sms',:body,'now','now','now')");
    $insert->execute([':id'=>'at-limit',':body'=>str_repeat('x',8186)]); // 3 bytes type + 3 timestamp
    $suite->same(0, $check->inspect()['visible_inbound_preview_over_bytes']);
    $insert->execute([':id'=>'over-limit',':body'=>str_repeat('x',8187)]);
    $suite->same(1, $check->inspect()['visible_inbound_preview_over_bytes']);
    $pdo->exec("UPDATE shared_messages SET deleted_at='now' WHERE ns_message_id='over-limit'");
    $suite->same(0, $check->inspect()['visible_inbound_preview_over_bytes']);
});

$suite->run('fixture discovered withdrawal rejects stale snapshot after concurrent notification enqueue', function () use ($suite): void {
    $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sms-discovery-race-' . bin2hex(random_bytes(12)) . '.sqlite';
    $a = null; $b = null; $operation = null; $queue = null;
    try {
        $options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC];
        $a = new PDO('sqlite:' . $path, null, null, $options);
        $a->exec('PRAGMA foreign_keys=ON');
        $suite->same('wal', strtolower((string) $a->query('PRAGMA journal_mode=WAL')->fetchColumn()));
        $a->exec('PRAGMA busy_timeout=0');
        (new Migrator())->migrate($a, dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations');
        $a->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
            ('discovery-admin','admin@example.invalid','hash','super_admin','active','now','now'),
            ('discovery-user','user@example.invalid','hash','user','active','now','now');
            INSERT INTO user_ns_links (user_id,ns_user,ns_domain,timezone,created_at,updated_at) VALUES (1,'alice','example.invalid','UTC','now','now');
            INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES ('15557654321','example.invalid','alice','Support',1,'now','now');
            INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,1,'now');
            INSERT INTO notification_preferences (owner_user_id,email_enabled,created_at,updated_at) VALUES (2,1,'now','now');
            CREATE TABLE fixture_shared_notification_queue (
                id INTEGER PRIMARY KEY AUTOINCREMENT, shared_message_id INTEGER NOT NULL REFERENCES shared_messages(id),
                recipient_user_id INTEGER NOT NULL REFERENCES users(id), status TEXT NOT NULL,
                claim_token TEXT, created_at TEXT NOT NULL, UNIQUE(shared_message_id,recipient_user_id));
            INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at)
                VALUES (1,1,'discovery-race','example.invalid','15557654321','now','now');
            INSERT INTO shared_messages (conversation_id,ns_message_id,direction,text,occurred_at,created_at,updated_at) VALUES
                (1,'race-msg-one','inbound','synthetic','2026-01-01T00:00:00Z','now','now'),
                (1,'race-msg-two','inbound','synthetic','2026-01-01T00:00:01Z','now','now'),
                (1,'race-msg-three','inbound','synthetic','2026-01-01T00:00:02Z','now','now')");
        (new SharedAccessProvisioning($a))->grant(1,2,1,[1]);
        $b = new PDO('sqlite:' . $path, null, null, $options);
        $b->exec('PRAGMA foreign_keys=ON'); $b->exec('PRAGMA busy_timeout=0');
        $queue = new SharedArchiveNotificationQueuePrototype($b);
        $suite->same(1, $queue->enqueue(1));
        $operation = new \SmsApp\Administration\FixtureSharedWithdrawalReconciliation($a);
        $audit = (int) $a->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
        $a->beginTransaction();
        $suite->same(1, (int) $a->query('SELECT COUNT(*) FROM fixture_shared_notification_queue')->fetchColumn());
        $suite->same(1, $queue->enqueue(2)); // committed after A's read snapshot
        try {
            $operation->runDiscovered(1,2,1,[1],true);
            throw new RuntimeException('Expected stale SQLite snapshot write to fail');
        } catch (PDOException $exception) {
            $suite->same(5, ((int) ($exception->errorInfo[1] ?? 0)) & 0xff);
        }
        $suite->true($a->inTransaction());
        $a->rollBack(); // retry must start with a new snapshot
        $suite->same(1, (int) $b->query('SELECT COUNT(*) FROM user_numbers WHERE user_id=2 AND sms_number_id=1')->fetchColumn());
        $suite->same($audit, (int) $b->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
        $suite->same(2, (int) $b->query("SELECT COUNT(*) FROM fixture_shared_notification_queue WHERE status='pending'")->fetchColumn());
        $b->beginTransaction();
        $suite->same(['user_id'=>2,'email'=>'user@example.invalid'],
            (new SharedArchiveNotificationEligibility($b))->recipient(1,2)); // stale eligible snapshot
        $suite->same(['withdrawal'=>['assignments_removed'=>1,'membership_removed'=>true],
            'notifications'=>['examined'=>2,'cancelled'=>2,'eligible'=>0,'skipped'=>0], 'sending'=>0,'uncertain'=>0],
            $operation->runDiscovered(1,2,1,[1],true));
        try {
            $queue->enqueue(3);
            throw new RuntimeException('Expected stale enqueue write to fail');
        } catch (PDOException $exception) {
            $suite->same(5, ((int) ($exception->errorInfo[1] ?? 0)) & 0xff);
        }
        $suite->true($b->inTransaction());
        $b->rollBack();
        $suite->same(0, $queue->enqueue(3)); // fresh eligibility sees withdrawal
        $suite->same(2, (int) $b->query("SELECT COUNT(*) FROM fixture_shared_notification_queue WHERE status='cancelled'")->fetchColumn());
        $suite->same(0, $queue->enqueue(1));
        $suite->same(0, (int) $b->query('SELECT COUNT(*) FROM smtp_notifications')->fetchColumn());
        $suite->same([], $b->query('PRAGMA foreign_key_check')->fetchAll());
    } finally {
        if ($a instanceof PDO && $a->inTransaction()) $a->rollBack();
        if ($b instanceof PDO && $b->inTransaction()) $b->rollBack();
        $operation = null; $queue = null; $a = null; $b = null;
        @unlink($path . '-wal'); @unlink($path . '-shm'); @unlink($path);
    }
});

$suite->run('fixture withdrawal discovers bounded scoped work and refuses partial cancellation', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("UPDATE users SET role='super_admin' WHERE id=1;
        INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('discovery-target','target@example.invalid','hash','user','active','now','now'),
        ('discovery-other','other@example.invalid','hash','user','active','now','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at)
        VALUES ('15550003333','example.invalid','alice','second',1,'now','now');
        INSERT INTO notification_preferences (owner_user_id,email_enabled,created_at,updated_at) VALUES (2,1,'now','now'),(3,1,'now','now');
        CREATE TABLE fixture_shared_notification_queue (
          id INTEGER PRIMARY KEY, shared_message_id INTEGER NOT NULL REFERENCES shared_messages(id),
          recipient_user_id INTEGER NOT NULL REFERENCES users(id), status TEXT NOT NULL, claim_token TEXT,
          created_at TEXT NOT NULL, UNIQUE(shared_message_id,recipient_user_id));
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at) VALUES
        (1,1,'discover-first','example.invalid','15557654321','now','now'),
        (1,2,'discover-second','example.invalid','15550003333','now','now')");
    $provision = new SharedAccessProvisioning($pdo);
    $provision->grant(1,2,1,[1,2]); $provision->grant(1,3,1,[1]);
    $msg = $pdo->prepare("INSERT INTO shared_messages (conversation_id,ns_message_id,direction,text,occurred_at,created_at,updated_at) VALUES (1,:name,'inbound','private','now','now','now')");
    $queue = $pdo->prepare("INSERT INTO fixture_shared_notification_queue (id,shared_message_id,recipient_user_id,status,created_at) VALUES (:id,:message,2,'pending','now')");
    for ($i=1; $i<=101; $i++) { $msg->execute([':name'=>'discovery-'.$i]); $queue->execute([':id'=>$i,':message'=>$i]); }
    $pdo->exec("INSERT INTO shared_messages (conversation_id,ns_message_id,direction,text,occurred_at,created_at,updated_at) VALUES
        (1,'discovery-sending','inbound','private','now','now','now'),(1,'discovery-uncertain','inbound','private','now','now','now'),
        (2,'discovery-other-number','inbound','private','now','now','now');
        INSERT INTO fixture_shared_notification_queue (id,shared_message_id,recipient_user_id,status,claim_token,created_at) VALUES
        (102,102,2,'sending','token','now'),(103,103,2,'uncertain',NULL,'now'),
        (104,104,2,'pending',NULL,'now'),(105,1,3,'pending',NULL,'now')");
    $operation = new \SmsApp\Administration\FixtureSharedWithdrawalReconciliation($pdo);
    $audit = (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
    $pdo->exec("PRAGMA foreign_keys=OFF; INSERT INTO fixture_shared_notification_queue (id,shared_message_id,recipient_user_id,status,created_at)
        VALUES (106,9999,2,'pending','now'); PRAGMA foreign_keys=ON");
    $suite->throws(static fn () => $operation->runDiscovered(1,2,1,[1],false));
    $suite->same($audit, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $pdo->exec('DELETE FROM fixture_shared_notification_queue WHERE id=106');
    $suite->throws(static fn () => $operation->runDiscovered(3,2,1,[1],false));
    $suite->throws(static fn () => $operation->runDiscovered(1,2,1,[1],false)); // 101 exceeds bound
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE user_id=2 AND sms_number_id=1')->fetchColumn());
    $suite->same($audit, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $suite->same(101, (int) $pdo->query("SELECT COUNT(*) FROM fixture_shared_notification_queue WHERE id<=101 AND status='pending'")->fetchColumn());
    $pdo->exec("UPDATE fixture_shared_notification_queue SET status='claimed', claim_token='token' WHERE id=1;
        UPDATE fixture_shared_notification_queue SET status='sent' WHERE id=101;
        CREATE TRIGGER fail_discovery BEFORE UPDATE ON fixture_shared_notification_queue WHEN OLD.id=2 AND NEW.status='cancelled'
        BEGIN SELECT RAISE(ABORT,'failure'); END");
    $suite->throws(static fn () => $operation->runDiscovered(1,2,1,[1],false));
    $suite->same('claimed', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=1')->fetchColumn());
    $suite->same($audit, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $pdo->exec('DROP TRIGGER fail_discovery');
    $expected = ['withdrawal'=>['assignments_removed'=>1,'membership_removed'=>false],
        'notifications'=>['examined'=>100,'cancelled'=>100,'eligible'=>0,'skipped'=>0], 'sending'=>1,'uncertain'=>1];
    $pdo->beginTransaction();
    $suite->same($expected, $operation->runDiscovered(1,2,1,[1,1],false));
    $pdo->rollBack();
    $suite->same('claimed', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=1')->fetchColumn());
    $suite->same($expected, $operation->runDiscovered(1,2,1,[1],false));
    $suite->same(100, (int) $pdo->query("SELECT COUNT(*) FROM fixture_shared_notification_queue WHERE status='cancelled'")->fetchColumn());
    $suite->same('sending', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=102')->fetchColumn());
    $suite->same('uncertain', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=103')->fetchColumn());
    $suite->same('pending', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=104')->fetchColumn());
    $suite->same('pending', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=105')->fetchColumn());
    $suite->same(['withdrawal'=>['assignments_removed'=>1,'membership_removed'=>true],
        'notifications'=>['examined'=>1,'cancelled'=>1,'eligible'=>0,'skipped'=>0], 'sending'=>1,'uncertain'=>1],
        $operation->runDiscovered(1,2,1,[2],true));
    $suite->same('cancelled', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=104')->fetchColumn());
    $suite->same('pending', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=105')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM smtp_notifications')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('fixture withdrawal and scoped notification reconciliation are atomic', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("UPDATE users SET role='super_admin' WHERE id=1;
        INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('withdraw-fixture','withdraw@example.invalid','hash','user','active','now','now'),
        ('withdraw-other','other@example.invalid','hash','user','active','now','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at)
        VALUES ('15550003333','example.invalid','alice','second',1,'now','now');
        INSERT INTO notification_preferences (owner_user_id,email_enabled,created_at,updated_at) VALUES (2,1,'now','now'),(3,1,'now','now');
        CREATE TABLE fixture_shared_notification_queue (
        id INTEGER PRIMARY KEY, shared_message_id INTEGER NOT NULL REFERENCES shared_messages(id),
        recipient_user_id INTEGER NOT NULL REFERENCES users(id),
        status TEXT NOT NULL CHECK(status IN ('pending','claimed','sending','uncertain','sent','cancelled')),
        claim_token TEXT, created_at TEXT NOT NULL, UNIQUE(shared_message_id,recipient_user_id));
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at) VALUES
        (1,1,'atomic-first','example.invalid','15557654321','now','now'),
        (1,2,'atomic-second','example.invalid','15550003333','now','now');
        INSERT INTO shared_messages (conversation_id,ns_message_id,direction,text,occurred_at,created_at,updated_at) VALUES
        (1,'atomic-a','inbound','private','now','now','now'),(2,'atomic-b','inbound','private','now','now','now'),
        (1,'atomic-c','inbound','private','now','now','now');
        INSERT INTO fixture_shared_notification_queue (id,shared_message_id,recipient_user_id,status,claim_token,created_at) VALUES
        (1,1,2,'pending',NULL,'now'),(2,2,2,'pending',NULL,'now'),
        (3,1,3,'pending',NULL,'now'),(4,3,2,'sending','0123456789abcdef0123456789abcdef','now')");
    $provision = new SharedAccessProvisioning($pdo);
    $provision->grant(1,2,1,[1,2]); $provision->grant(1,3,1,[1]);
    $operation = new \SmsApp\Administration\FixtureSharedWithdrawalReconciliation($pdo);
    $audit = (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
    $suite->throws(static fn () => $operation->run(3,2,1,[1],false,[1]));
    foreach ([[2],[3],[999]] as $wrongScope) {
        $suite->throws(static fn () => $operation->run(1,2,1,[1],false,$wrongScope));
    }
    $suite->throws(static fn () => $operation->run(1,2,1,[1],false,array_fill(0,101,1)));
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE user_id=2 AND sms_number_id=1')->fetchColumn());
    $suite->same($audit, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $pdo->exec("CREATE TRIGGER fail_fixture_reconcile BEFORE UPDATE ON fixture_shared_notification_queue
        WHEN OLD.id=1 BEGIN SELECT RAISE(ABORT,'injected fixture failure'); END");
    $suite->throws(static fn () => $operation->run(1,2,1,[1],false,[1,4]));
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE user_id=2 AND sms_number_id=1')->fetchColumn());
    $suite->same($audit, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $pdo->beginTransaction();
    $suite->throws(static fn () => $operation->run(1,2,1,[1],false,[1]));
    $suite->true($pdo->inTransaction());
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE user_id=2 AND sms_number_id=1')->fetchColumn());
    $suite->same($audit, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $pdo->rollBack();
    $pdo->exec('DROP TRIGGER fail_fixture_reconcile');
    $expected = ['withdrawal'=>['assignments_removed'=>1,'membership_removed'=>false],
        'notifications'=>['examined'=>2,'cancelled'=>1,'eligible'=>0,'skipped'=>1]];
    $pdo->beginTransaction();
    $suite->same($expected, $operation->run(1,2,1,[1],false,[1,4,1]));
    $suite->same('cancelled', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=1')->fetchColumn());
    $pdo->rollBack();
    $suite->same('pending', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=1')->fetchColumn());
    $suite->same($audit, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $suite->same($expected, $operation->run(1,2,1,[1],false,[1,4]));
    $suite->same('sending', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=4')->fetchColumn());
    $suite->same('pending', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=2')->fetchColumn());
    $suite->same('pending', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=3')->fetchColumn());
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE user_id=2 AND sms_number_id=2')->fetchColumn());
    $suite->same(['withdrawal'=>['assignments_removed'=>1,'membership_removed'=>true],
        'notifications'=>['examined'=>2,'cancelled'=>1,'eligible'=>0,'skipped'=>1]],
        $operation->run(1,2,1,[2],true,[1,2]));
    $suite->same('cancelled', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=2')->fetchColumn());
    $suite->same('pending', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=3')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM smtp_notifications')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('fixture notification batch reconciles ineligible pending and claims without touching started work', function () use ($suite): void {
    $pdo = phase4Database();
    $queue = new SharedArchiveNotificationQueuePrototype($pdo);
    $suite->throws(static fn () => $queue->cancelIneligibleBatch([]));
    $suite->throws(static fn () => $queue->cancelIneligibleBatch(array_fill(0,101,1)));
    $suite->throws(static fn () => $queue->cancelIneligibleBatch([1,'2']));
    $suite->throws(static fn () => $queue->cancelIneligibleBatch([0]));
    $suite->throws(static fn () => $queue->cancelIneligibleBatch([5=>1]));
    $pdo->exec("CREATE TABLE fixture_shared_notification_queue (
        id INTEGER PRIMARY KEY, shared_message_id INTEGER NOT NULL REFERENCES shared_messages(id),
        recipient_user_id INTEGER NOT NULL REFERENCES users(id),
        status TEXT NOT NULL CHECK(status IN ('pending','claimed','sending','uncertain','sent','cancelled')),
        claim_token TEXT, created_at TEXT NOT NULL, UNIQUE(shared_message_id,recipient_user_id));
        INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('batch-user','batch@example.invalid','hash','user','active','now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (2,1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now');
        INSERT INTO notification_preferences (owner_user_id,email_enabled,created_at,updated_at) VALUES (1,1,'now','now'),(2,1,'now','now');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at)
            VALUES (1,1,'batch-session','example.invalid','15557654321','now','now');
        INSERT INTO shared_messages (conversation_id,ns_message_id,direction,text,occurred_at,created_at,updated_at) VALUES
        (1,'batch-1','inbound','private','now','now','now'),(1,'batch-2','inbound','private','now','now','now'),
        (1,'batch-3','inbound','private','now','now','now'),(1,'batch-4','inbound','private','now','now','now'),
        (1,'batch-5','inbound','private','now','now','now');
        INSERT INTO fixture_shared_notification_queue (id,shared_message_id,recipient_user_id,status,claim_token,created_at) VALUES
        (1,1,2,'pending',NULL,'now'),(2,2,2,'claimed','0123456789abcdef0123456789abcdef','now'),
        (3,3,2,'sending','0123456789abcdef0123456789abcdef','now'),(4,4,2,'uncertain',NULL,'now'),
        (5,5,1,'pending',NULL,'now');
        DELETE FROM user_numbers WHERE user_id=2 AND sms_number_id=1");
    $suite->same(['examined'=>0,'cancelled'=>0,'eligible'=>0,'skipped'=>0], $queue->cancelIneligibleBatch([]));
    // Abort midway: the prototype must roll back its own transaction.
    $pdo->exec("CREATE TRIGGER fixture_batch_failure BEFORE UPDATE ON fixture_shared_notification_queue
        WHEN OLD.id=2 BEGIN SELECT RAISE(ABORT,'fixture failure'); END");
    $suite->throws(static fn () => $queue->cancelIneligibleBatch([1,2]));
    $suite->same(false, $pdo->inTransaction());
    $suite->same('pending', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=1')->fetchColumn());
    $pdo->beginTransaction();
    $suite->throws(static fn () => $queue->cancelIneligibleBatch([1,2]));
    $suite->true($pdo->inTransaction());
    $pdo->rollBack(); // Caller owns rollback after a batch failure.
    $suite->same('pending', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=1')->fetchColumn());
    $pdo->exec('DROP TRIGGER fixture_batch_failure');
    $pdo->beginTransaction();
    $suite->same(['examined'=>5,'cancelled'=>2,'eligible'=>1,'skipped'=>2], $queue->cancelIneligibleBatch([1,1,2,3,4,5]));
    $suite->same(null, $queue->claimedRecipient(2,'0123456789abcdef0123456789abcdef'));
    $pdo->rollBack();
    $suite->same('claimed', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=2')->fetchColumn());
    $suite->same(['examined'=>6,'cancelled'=>2,'eligible'=>1,'skipped'=>3], $queue->cancelIneligibleBatch([1,2,3,4,5,999]));
    $suite->same(null, $pdo->query('SELECT claim_token FROM fixture_shared_notification_queue WHERE id=2')->fetchColumn());
    $suite->same('sending', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=3')->fetchColumn());
    $suite->same('uncertain', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=4')->fetchColumn());
    $suite->same('pending', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=5')->fetchColumn());
    $pdo->exec("INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now')");
    $suite->same(['examined'=>2,'cancelled'=>0,'eligible'=>0,'skipped'=>2], $queue->cancelIneligibleBatch([1,2]));
    $suite->same(null, $queue->pendingRecipient(1)); // Regrant does not resurrect cancelled work.
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM smtp_notifications')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared archive fixture notification queue deduplicates and rechecks recipients', function () use ($suite): void {
    $pdo = phase4Database();
    $queue = new SharedArchiveNotificationQueuePrototype($pdo);
    $suite->throws(static fn () => $queue->enqueue(1)); // No production migration creates the fixture table.
    $suite->throws(static fn () => $queue->cancelIfIneligible(1));
    $suite->same(false, $pdo->inTransaction());
    $pdo->exec("CREATE TABLE fixture_shared_notification_queue (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        shared_message_id INTEGER NOT NULL REFERENCES shared_messages(id) ON DELETE CASCADE,
        recipient_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        status TEXT NOT NULL CHECK(status IN ('pending','cancelled')),
        created_at TEXT NOT NULL, UNIQUE(shared_message_id,recipient_user_id));
        INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('queue-shared','queue-shared@example.invalid','hash','user','active','now','now'),
        ('queue-isolated','queue-isolated@example.invalid','hash','user','active','now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (2,1,'now','now'),(3,1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now');
        INSERT INTO notification_preferences (owner_user_id,email_enabled,created_at,updated_at) VALUES
        (1,1,'now','now'),(2,1,'now','now'),(3,1,'now','now');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at)
        VALUES (1,1,'queue-fixture','example.invalid','15557654321','now','now');
        INSERT INTO shared_messages (conversation_id,ns_message_id,direction,text,occurred_at,created_at,updated_at) VALUES
        (1,'queue-inbound','inbound','private text','now','now','now'),
        (1,'queue-outbound','outbound','outbound','now','now','now'),
        (1,'queue-second','inbound','second','now','now','now')");
    $pdo->exec("CREATE TRIGGER fixture_queue_failure BEFORE INSERT ON fixture_shared_notification_queue
        WHEN NEW.recipient_user_id=2 BEGIN SELECT RAISE(ABORT,'fixture_failure'); END");
    $suite->throws(static fn () => $queue->enqueue(1));
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM fixture_shared_notification_queue')->fetchColumn());
    $pdo->beginTransaction();
    $suite->throws(static fn () => $queue->enqueue(1));
    $suite->true($pdo->inTransaction());
    $pdo->rollBack(); // A caller-owned transaction must be rolled back after an error.
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM fixture_shared_notification_queue')->fetchColumn());
    $pdo->exec('DROP TRIGGER fixture_queue_failure');
    $suite->same(2, $queue->enqueue(1));
    $suite->same(0, $queue->enqueue(1));
    $suite->same(0, $queue->enqueue(2));
    $suite->same(0, $queue->enqueue(9999));
    $suite->same(2, (int) $pdo->query('SELECT COUNT(*) FROM fixture_shared_notification_queue')->fetchColumn());
    $suite->same(['user_id'=>1,'email'=>'outbound-owner@example.invalid'], $queue->pendingRecipient(1));
    $suite->same(['user_id'=>2,'email'=>'queue-shared@example.invalid'], $queue->pendingRecipient(2));
    $suite->same(null, $queue->pendingRecipient(999));
    $suite->same(false, $queue->cancelIfIneligible(1));
    $suite->same(false, $queue->cancelIfIneligible(999));
    $suite->same(false, $queue->cancelIfIneligible(0));
    $pdo->beginTransaction();
    $pdo->exec('DELETE FROM user_numbers WHERE user_id=2 AND sms_number_id=1');
    $suite->same(true, $queue->cancelIfIneligible(2));
    $suite->same(null, $queue->pendingRecipient(2));
    $suite->true($pdo->inTransaction());
    $pdo->rollBack();
    $suite->same(['user_id'=>2,'email'=>'queue-shared@example.invalid'], $queue->pendingRecipient(2));
    $pdo->beginTransaction();
    $suite->same(2, $queue->enqueue(3));
    $suite->true($pdo->inTransaction());
    $pdo->rollBack();
    $suite->same(2, (int) $pdo->query('SELECT COUNT(*) FROM fixture_shared_notification_queue')->fetchColumn());
    $pdo->exec('DELETE FROM user_numbers WHERE user_id=2 AND sms_number_id=1');
    $suite->same(null, $queue->pendingRecipient(2));
    $pdo->exec("CREATE TRIGGER fixture_cancel_failure BEFORE UPDATE ON fixture_shared_notification_queue
        WHEN NEW.id=2 BEGIN SELECT RAISE(ABORT,'fixture_cancel_failure'); END");
    $suite->throws(static fn () => $queue->cancelIfIneligible(2));
    $suite->same('pending', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=2')->fetchColumn());
    $suite->same(false, $pdo->inTransaction());
    $pdo->exec('DROP TRIGGER fixture_cancel_failure');
    $suite->same(1, $queue->enqueue(3));
    $pdo->exec("INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now'); UPDATE notification_preferences SET email_enabled=0 WHERE owner_user_id=2");
    $suite->same(null, $queue->pendingRecipient(2));
    $pdo->exec("UPDATE notification_preferences SET email_enabled=1 WHERE owner_user_id=2; UPDATE users SET status='disabled' WHERE id=2");
    $suite->same(null, $queue->pendingRecipient(2));
    $pdo->exec("UPDATE users SET status='active',email='new@example.invalid' WHERE id=2; DELETE FROM provider_identity_memberships WHERE user_id=2 AND identity_id=1");
    $suite->same(null, $queue->pendingRecipient(2));
    $pdo->exec("INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (2,1,'now','now')");
    $suite->same(['user_id'=>2,'email'=>'new@example.invalid'], $queue->pendingRecipient(2));
    $pdo->exec('UPDATE notification_preferences SET email_enabled=0 WHERE owner_user_id=2');
    $suite->same(true, $queue->cancelIfIneligible(2));
    $suite->same(false, $queue->cancelIfIneligible(2));
    $pdo->exec('UPDATE notification_preferences SET email_enabled=1 WHERE owner_user_id=2');
    $suite->same(null, $queue->pendingRecipient(2));
    $suite->same(0, $queue->enqueue(1)); // Cancelled records are not resurrected by duplicate events.
    $pdo->exec("UPDATE shared_messages SET deleted_at='now' WHERE id=1");
    $suite->same(null, $queue->pendingRecipient(1));
    $suite->same(true, $queue->cancelIfIneligible(1));
    $suite->same(false, $queue->cancelIfIneligible(1));
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM smtp_notifications')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shared_notification_archive')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
    $pdo->exec('PRAGMA foreign_keys=OFF');
    $suite->throws(static fn () => $queue->enqueue(3));
    $suite->same(false, $pdo->inTransaction());
});

$suite->run('shared fixture notification claims are token-bound and recheck eligibility', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("CREATE TABLE fixture_shared_notification_queue (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        shared_message_id INTEGER NOT NULL REFERENCES shared_messages(id) ON DELETE CASCADE,
        recipient_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        status TEXT NOT NULL CHECK(status IN ('pending','claimed','cancelled')),
        claim_token TEXT, created_at TEXT NOT NULL, UNIQUE(shared_message_id,recipient_user_id),
        CHECK((status='claimed' AND claim_token IS NOT NULL) OR (status<>'claimed' AND claim_token IS NULL)));
        INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('claim-shared','claim-shared@example.invalid','hash','user','active','now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (2,1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now');
        INSERT INTO notification_preferences (owner_user_id,email_enabled,created_at,updated_at) VALUES (1,1,'now','now'),(2,1,'now','now');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at)
        VALUES (1,1,'claim-fixture','example.invalid','15557654321','now','now');
        INSERT INTO shared_messages (conversation_id,ns_message_id,direction,text,occurred_at,created_at,updated_at)
        VALUES (1,'claim-message','inbound','private content','now','now','now')");
    $queue = new SharedArchiveNotificationQueuePrototype($pdo);
    $suite->same(2, $queue->enqueue(1));
    $claim = $queue->claim(2);
    $suite->true(is_array($claim));
    $suite->same(1, preg_match('/^[a-f0-9]{32}$/D', $claim['token']));
    $suite->same(['user_id'=>2,'email'=>'claim-shared@example.invalid'], $claim['recipient']);
    $suite->same(null, $queue->claim(2));
    $suite->same(null, $queue->pendingRecipient(2));
    $suite->same(false, $queue->cancelIfIneligible(2)); // claimed items are not silently changed
    $suite->same($claim['recipient'], $queue->claimedRecipient(2, $claim['token']));
    $wrongToken = $claim['token'] === str_repeat('0',32) ? str_repeat('1',32) : str_repeat('0',32);
    $suite->same(null, $queue->claimedRecipient(2, $wrongToken));
    $suite->same(false, $queue->release(2, $wrongToken));
    $suite->same(false, $queue->release(2, 'bad-token'));
    $pdo->beginTransaction();
    $pdo->exec('DELETE FROM user_numbers WHERE user_id=2 AND sms_number_id=1');
    $suite->same(null, $queue->claimedRecipient(2, $claim['token']));
    $suite->true($pdo->inTransaction());
    $pdo->rollBack();
    $suite->same($claim['recipient'], $queue->claimedRecipient(2, $claim['token']));
    $pdo->exec("UPDATE users SET email='new-claim@example.invalid' WHERE id=2");
    $suite->same(['user_id'=>2,'email'=>'new-claim@example.invalid'], $queue->claimedRecipient(2, $claim['token']));
    $pdo->exec('UPDATE notification_preferences SET email_enabled=0 WHERE owner_user_id=2');
    $suite->same(null, $queue->claimedRecipient(2, $claim['token']));
    $suite->same(true, $queue->release(2, $claim['token']));
    $suite->same(false, $queue->release(2, $claim['token']));
    $suite->same(null, $queue->claim(2));
    $suite->same(true, $queue->cancelIfIneligible(2));
    $pdo->exec('UPDATE notification_preferences SET email_enabled=1 WHERE owner_user_id=2');
    $suite->same(null, $queue->claim(2));
    $pdo->beginTransaction();
    $claimOne = $queue->claim(1);
    $suite->true(is_array($claimOne));
    $pdo->rollBack();
    $suite->same(null, $queue->claimedRecipient(1, $claimOne['token']));
    $suite->same(['user_id'=>1,'email'=>'outbound-owner@example.invalid'], $queue->pendingRecipient(1));
    $claimOne = $queue->claim(1);
    $suite->true(is_array($claimOne));
    $suite->same(false, $queue->cancelClaimIfIneligible(1, $claimOne['token']));
    $suite->same(false, $queue->cancelClaimIfIneligible(1, 'bad'));
    $wrongOne = $claimOne['token'] === str_repeat('0',32) ? str_repeat('1',32) : str_repeat('0',32);
    $suite->same(false, $queue->cancelClaimIfIneligible(1, $wrongOne));
    $suite->same(false, $queue->cancelClaimIfIneligible(2, $claimOne['token']));
    $pdo->beginTransaction();
    $pdo->exec('DELETE FROM user_numbers WHERE user_id=1 AND sms_number_id=1');
    $suite->same(true, $queue->cancelClaimIfIneligible(1, $claimOne['token']));
    $suite->same(null, $queue->claimedRecipient(1, $claimOne['token']));
    $pdo->rollBack();
    $suite->same($claimOne['recipient'], $queue->claimedRecipient(1, $claimOne['token']));
    $pdo->exec("UPDATE users SET status='disabled' WHERE id=1;
        CREATE TRIGGER claim_cancel_failure BEFORE UPDATE ON fixture_shared_notification_queue
        WHEN OLD.id=1 BEGIN SELECT RAISE(ABORT,'claim_cancel_failure'); END");
    $suite->same(false, $queue->cancelClaimIfIneligible(1, $wrongOne));
    $suite->throws(static fn () => $queue->cancelClaimIfIneligible(1, $claimOne['token']));
    $suite->same(false, $pdo->inTransaction());
    $suite->same('claimed', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=1')->fetchColumn());
    $pdo->exec('DROP TRIGGER claim_cancel_failure');
    $suite->same(true, $queue->cancelClaimIfIneligible(1, $claimOne['token']));
    $suite->same(false, $queue->cancelClaimIfIneligible(1, $claimOne['token']));
    $suite->same(false, $queue->release(1, $claimOne['token']));
    $suite->same(null, $pdo->query('SELECT claim_token FROM fixture_shared_notification_queue WHERE id=1')->fetchColumn());
    $pdo->exec("UPDATE users SET status='active' WHERE id=1");
    $suite->same(null, $queue->claim(1)); // cancelled rows stay terminal in the fixture
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM smtp_notifications')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shared_notification_archive')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared fixture claims handle competing sqlite snapshots without duplicate claims', function () use ($suite): void {
    $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sms-claim-fixture-' . bin2hex(random_bytes(12)) . '.sqlite';
    $a = null; $b = null; $queueA = null; $queueB = null;
    try {
        $a = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $a->exec('PRAGMA foreign_keys=ON');
        $suite->same('wal', strtolower((string) $a->query('PRAGMA journal_mode=WAL')->fetchColumn()));
        $a->exec('PRAGMA busy_timeout=0');
        (new Migrator())->migrate($a, dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations');
        $a->exec("CREATE TABLE fixture_shared_notification_queue (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            shared_message_id INTEGER NOT NULL REFERENCES shared_messages(id) ON DELETE CASCADE,
            recipient_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            status TEXT NOT NULL CHECK(status IN ('pending','claimed','cancelled')),
            claim_token TEXT, created_at TEXT NOT NULL, UNIQUE(shared_message_id,recipient_user_id),
            CHECK((status='claimed' AND claim_token IS NOT NULL) OR (status<>'claimed' AND claim_token IS NULL)));
            INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at)
            VALUES ('claim-race','claim-race@example.invalid','hash','user','active','now','now');
            INSERT INTO user_ns_links (user_id,ns_user,ns_domain,timezone,created_at,updated_at) VALUES (1,'alice','example.invalid','UTC','now','now');
            INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES ('15557654321','example.invalid','alice','Support',1,'now','now');
            INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,1,'now');
            INSERT INTO notification_preferences (owner_user_id,email_enabled,created_at,updated_at) VALUES (1,1,'now','now');
            INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at)
            VALUES (1,1,'claim-race','example.invalid','15557654321','now','now');
            INSERT INTO shared_messages (conversation_id,ns_message_id,direction,occurred_at,created_at,updated_at)
            VALUES (1,'claim-race-message','inbound','now','now','now')");
        $b = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $b->exec('PRAGMA foreign_keys=ON'); $b->exec('PRAGMA busy_timeout=0');
        $queueA = new SharedArchiveNotificationQueuePrototype($a);
        $queueB = new SharedArchiveNotificationQueuePrototype($b);
        $suite->same(1, $queueA->enqueue(1));
        $a->beginTransaction();
        $suite->same(['user_id'=>1,'email'=>'claim-race@example.invalid'], $queueA->pendingRecipient(1));
        $claim = $queueB->claim(1);
        $suite->true(is_array($claim));
        try {
            $queueA->claim(1);
            throw new RuntimeException('Expected stale SQLite write to fail');
        } catch (PDOException $exception) {
            $suite->same(5, ((int) ($exception->errorInfo[1] ?? 0)) & 0xff); // SQLITE_BUSY or extended SQLITE_BUSY_SNAPSHOT
        }
        $suite->true($a->inTransaction());
        $a->rollBack();
        $suite->same(null, $queueA->claim(1));
        $suite->same($claim['recipient'], $queueA->claimedRecipient(1, $claim['token']));
        // An already-open read snapshot cannot observe a later revocation.
        $a->beginTransaction();
        $suite->same($claim['recipient'], $queueA->claimedRecipient(1, $claim['token']));
        $b->exec('DELETE FROM user_numbers WHERE user_id=1 AND sms_number_id=1');
        $suite->same($claim['recipient'], $queueA->claimedRecipient(1, $claim['token']));
        $a->rollBack();
        $suite->same(null, $queueA->claimedRecipient(1, $claim['token']));
        $suite->same(true, $queueB->release(1, $claim['token']));
        $suite->same(null, $queueA->claim(1));
        $b->exec("INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,1,'now')");
        $newClaim = $queueA->claim(1);
        $suite->true(is_array($newClaim));
        $suite->same(false, $queueB->release(1, $claim['token']));
        $suite->same($newClaim['recipient'], $queueB->claimedRecipient(1, $newClaim['token']));
        $a->beginTransaction();
        $suite->same($newClaim['recipient'], $queueA->claimedRecipient(1, $newClaim['token']));
        $b->exec('DELETE FROM user_numbers WHERE user_id=1 AND sms_number_id=1');
        $suite->same(false, $queueA->cancelClaimIfIneligible(1, $newClaim['token'])); // stale snapshot
        $a->rollBack();
        $suite->same(true, $queueA->cancelClaimIfIneligible(1, $newClaim['token']));
        $suite->same(false, $queueB->release(1, $newClaim['token']));
        $suite->same(0, (int) $a->query('SELECT COUNT(*) FROM smtp_notifications')->fetchColumn());
    } finally {
        if ($a instanceof PDO && $a->inTransaction()) $a->rollBack();
        if ($b instanceof PDO && $b->inTransaction()) $b->rollBack();
        $queueA = null; $queueB = null; $a = null; $b = null;
        @unlink($path . '-wal'); @unlink($path . '-shm'); @unlink($path);
    }
});

$suite->run('shared fixture uncertain notifications require confirmation and current eligibility', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("CREATE TABLE fixture_shared_notification_queue (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        shared_message_id INTEGER NOT NULL REFERENCES shared_messages(id) ON DELETE CASCADE,
        recipient_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        status TEXT NOT NULL CHECK(status IN ('pending','claimed','cancelled','uncertain')),
        claim_token TEXT, created_at TEXT NOT NULL, UNIQUE(shared_message_id,recipient_user_id),
        CHECK((status='claimed' AND claim_token IS NOT NULL) OR (status<>'claimed' AND claim_token IS NULL)));
        INSERT INTO notification_preferences (owner_user_id,email_enabled,created_at,updated_at) VALUES (1,1,'now','now');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at)
        VALUES (1,1,'uncertain-fixture','example.invalid','15557654321','now','now');
        INSERT INTO shared_messages (conversation_id,ns_message_id,direction,text,occurred_at,created_at,updated_at)
        VALUES (1,'uncertain-message','inbound','private','now','now','now')");
    $queue = new SharedArchiveNotificationQueuePrototype($pdo);
    $suite->same(1, $queue->enqueue(1));
    $claim = $queue->claim(1);
    $suite->true(is_array($claim));
    $wrongToken = $claim['token'] === str_repeat('0',32) ? str_repeat('1',32) : str_repeat('0',32);
    $suite->same(false, $queue->markUncertain(1, $wrongToken));
    $suite->same(false, $queue->markUncertain(1, 'invalid'));
    $pdo->beginTransaction();
    $suite->same(true, $queue->markUncertain(1, $claim['token']));
    $suite->true($pdo->inTransaction());
    $pdo->rollBack();
    $suite->same($claim['recipient'], $queue->claimedRecipient(1, $claim['token']));
    $pdo->exec("CREATE TRIGGER uncertain_fixture_failure BEFORE UPDATE ON fixture_shared_notification_queue
        WHEN NEW.status='uncertain' BEGIN SELECT RAISE(ABORT,'fixture_failure'); END");
    $suite->throws(static fn () => $queue->markUncertain(1, $claim['token']));
    $suite->same(false, $pdo->inTransaction());
    $suite->same($claim['recipient'], $queue->claimedRecipient(1, $claim['token']));
    $pdo->exec('DROP TRIGGER uncertain_fixture_failure');
    $suite->same(true, $queue->markUncertain(1, $claim['token']));
    $suite->same(false, $queue->markUncertain(1, $claim['token']));
    $suite->same(null, $queue->claim(1));
    $suite->same(null, $queue->pendingRecipient(1));
    $suite->same(false, $queue->release(1, $claim['token']));
    $suite->same(0, $queue->enqueue(1)); // An event replay cannot silently retry uncertainty.
    $suite->same(false, $queue->retryUncertain(1, false));
    $pdo->exec('DELETE FROM user_numbers WHERE user_id=1 AND sms_number_id=1');
    $suite->same(false, $queue->retryUncertain(1, true));
    $suite->same('uncertain', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=1')->fetchColumn());
    $pdo->exec("INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,1,'now'); UPDATE users SET status='disabled' WHERE id=1");
    $suite->same(false, $queue->retryUncertain(1, true));
    $pdo->exec("UPDATE users SET status='active' WHERE id=1; UPDATE notification_preferences SET email_enabled=0 WHERE owner_user_id=1");
    $suite->same(false, $queue->retryUncertain(1, true));
    $pdo->exec("UPDATE notification_preferences SET email_enabled=1 WHERE owner_user_id=1; UPDATE shared_messages SET deleted_at='now' WHERE id=1");
    $suite->same(false, $queue->retryUncertain(1, true));
    $pdo->exec("UPDATE shared_messages SET deleted_at=NULL WHERE id=1; UPDATE users SET email='invalid' WHERE id=1");
    $suite->same(false, $queue->retryUncertain(1, true));
    $pdo->exec("UPDATE users SET email='outbound-owner@example.invalid' WHERE id=1;
        CREATE TRIGGER uncertain_retry_failure BEFORE UPDATE ON fixture_shared_notification_queue
        WHEN NEW.status='pending' BEGIN SELECT RAISE(ABORT,'fixture_failure'); END");
    $suite->throws(static fn () => $queue->retryUncertain(1, true));
    $suite->same(false, $pdo->inTransaction());
    $suite->same('uncertain', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=1')->fetchColumn());
    $pdo->exec('DROP TRIGGER uncertain_retry_failure');
    $pdo->beginTransaction();
    $suite->same(true, $queue->retryUncertain(1, true));
    $pdo->rollBack();
    $suite->same('uncertain', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=1')->fetchColumn());
    $suite->same(true, $queue->retryUncertain(1, true));
    $suite->same(false, $queue->retryUncertain(1, true));
    $newClaim = $queue->claim(1);
    $suite->true(is_array($newClaim));
    $suite->same(false, $queue->markUncertain(1, $claim['token']));
    $suite->same($newClaim['recipient'], $queue->claimedRecipient(1, $newClaim['token']));
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM smtp_notifications')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shared_notification_archive')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared fixture attempt boundary prevents automatic release after start', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("CREATE TABLE fixture_shared_notification_queue (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        shared_message_id INTEGER NOT NULL REFERENCES shared_messages(id) ON DELETE CASCADE,
        recipient_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        status TEXT NOT NULL CHECK(status IN ('pending','claimed','sending','sent','cancelled','uncertain')),
        claim_token TEXT, created_at TEXT NOT NULL, UNIQUE(shared_message_id,recipient_user_id),
        CHECK((status IN ('claimed','sending') AND claim_token IS NOT NULL) OR (status NOT IN ('claimed','sending') AND claim_token IS NULL)));
        INSERT INTO notification_preferences (owner_user_id,email_enabled,created_at,updated_at) VALUES (1,1,'now','now');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at)
        VALUES (1,1,'attempt-fixture','example.invalid','15557654321','now','now');
        INSERT INTO shared_messages (conversation_id,ns_message_id,direction,occurred_at,created_at,updated_at) VALUES
        (1,'attempt-one','inbound','now','now','now'),(1,'attempt-two','inbound','now','now','now')");
    $queue = new SharedArchiveNotificationQueuePrototype($pdo);
    $suite->same(1, $queue->enqueue(1));
    $claim = $queue->claim(1);
    $suite->true(is_array($claim));
    $wrong = $claim['token'] === str_repeat('0',32) ? str_repeat('1',32) : str_repeat('0',32);
    $suite->same(null, $queue->beginAttempt(1, $wrong));
    $suite->same(false, $queue->finishAttempt(1, $claim['token'], 'accepted')); // not started
    $pdo->beginTransaction();
    $suite->throws(static fn () => $queue->beginAttempt(1, $claim['token']));
    $suite->throws(static fn () => $queue->finishAttempt(1, $claim['token'], 'unknown'));
    $suite->true($pdo->inTransaction());
    $pdo->rollBack();
    $pdo->exec('DELETE FROM user_numbers WHERE user_id=1 AND sms_number_id=1');
    $suite->same(null, $queue->beginAttempt(1, $claim['token']));
    $suite->same('claimed', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=1')->fetchColumn());
    $pdo->exec("INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,1,'now');
        CREATE TRIGGER fixture_attempt_failure BEFORE UPDATE ON fixture_shared_notification_queue
        WHEN NEW.status='sending' BEGIN SELECT RAISE(ABORT,'fixture_attempt_failure'); END");
    $suite->throws(static fn () => $queue->beginAttempt(1, $claim['token']));
    $suite->same(false, $pdo->inTransaction());
    $suite->same('claimed', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=1')->fetchColumn());
    $pdo->exec('DROP TRIGGER fixture_attempt_failure');
    $suite->same($claim['recipient'], $queue->beginAttempt(1, $claim['token']));
    $suite->same(false, $queue->release(1, $claim['token']));
    $suite->same(false, $queue->markUncertain(1, $claim['token']));
    $suite->same(false, $queue->cancelClaimIfIneligible(1, $claim['token']));
    $suite->same(null, $queue->claimedRecipient(1, $claim['token']));
    $suite->same(0, $queue->enqueue(1));
    $suite->same(false, $queue->finishAttempt(1, $wrong, 'unknown'));
    $suite->same(false, $queue->finishAttempt(1, $claim['token'], 'unexpected'));
    // Revocation after attempt start cannot establish whether a transport accepted it.
    $pdo->exec("DELETE FROM user_numbers WHERE user_id=1 AND sms_number_id=1;
        CREATE TRIGGER fixture_outcome_failure BEFORE UPDATE ON fixture_shared_notification_queue
        WHEN NEW.status='uncertain' BEGIN SELECT RAISE(ABORT,'fixture_outcome_failure'); END");
    $suite->throws(static fn () => $queue->finishAttempt(1, $claim['token'], 'unknown'));
    $suite->same(false, $pdo->inTransaction());
    $suite->same('sending', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=1')->fetchColumn());
    $suite->same(false, $queue->release(1, $claim['token']));
    $pdo->exec('DROP TRIGGER fixture_outcome_failure');
    $suite->same(true, $queue->finishAttempt(1, $claim['token'], 'unknown'));
    $suite->same('uncertain', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE id=1')->fetchColumn());
    $suite->same(false, $queue->retryUncertain(1, true));
    $pdo->exec("INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,1,'now')");
    $suite->same(true, $queue->retryUncertain(1, true));
    $suite->same(1, $queue->enqueue(2));
    $secondId = (int) $pdo->query('SELECT id FROM fixture_shared_notification_queue WHERE shared_message_id=2')->fetchColumn();
    $claim2 = $queue->claim($secondId);
    $suite->true(is_array($claim2));
    $suite->same($claim2['recipient'], $queue->beginAttempt($secondId, $claim2['token']));
    $suite->same(true, $queue->finishAttempt($secondId, $claim2['token'], 'accepted'));
    $suite->same('sent', $pdo->query('SELECT status FROM fixture_shared_notification_queue WHERE shared_message_id=2')->fetchColumn());
    $suite->same(false, $queue->finishAttempt($secondId, $claim2['token'], 'accepted'));
    $suite->same(false, $queue->retryUncertain($secondId, true));
    $suite->same(0, $queue->enqueue(2));
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM smtp_notifications')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shared_notification_archive')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared archive bulk actions are bounded authorized and atomic', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('bulk-shared','bulk-shared@example.invalid','hash','user','active','now','now'),
        ('bulk-isolated','bulk-isolated@example.invalid','hash','user','active','now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (2,1,'now','now'),(3,1,'now','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at)
        VALUES ('15550003333','example.invalid','alice','private',1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,2,'now'),(2,1,'now');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,last_status,created_at,updated_at) VALUES
        (1,1,'bulk-a','example.invalid','15557654321','unread','now','now'),
        (1,1,'bulk-b','example.invalid','15557654321','unread','now','now'),
        (1,2,'bulk-private','example.invalid','15550003333','unread','now','now')");
    $bulk = new SharedArchiveBulkActions($pdo);
    $reader = new SharedArchiveReader($pdo);
    $suite->same(2, $bulk->setReadStatus(2, [1,2,1], false));
    $suite->same('read', $reader->thread(1,1)['conversation']['current_status']);
    $suite->same('read', $reader->thread(1,2)['conversation']['current_status']);
    $suite->throws(static fn () => $bulk->setReadStatus(2, [1,3], true));
    $suite->same('read', $reader->thread(1,1)['conversation']['current_status']); // first update rolled back
    $suite->throws(static fn () => $bulk->moveToFolder(2, [1,999], 'spam'));
    $suite->same('inbox', $reader->thread(1,1)['conversation']['current_folder_key']);
    $suite->same(2, $bulk->moveToFolder(2, [1,2], 'deleted'));
    $suite->same('deleted', $reader->thread(1,1,['folder'=>'deleted'])['conversation']['current_folder_key']);
    $suite->same(null, $pdo->query('SELECT local_deleted_at FROM shared_conversations WHERE id=1')->fetchColumn());
    $suite->same(2, $bulk->moveToFolder(2, [1,2], 'inbox'));
    $suite->throws(static fn () => $bulk->moveToFolder(2, [1,2], 'custom'));
    $suite->throws(static fn () => $bulk->setReadStatus(2, [], true));
    $suite->throws(static fn () => $bulk->setReadStatus(2, [1,'2'], true));
    $suite->throws(static fn () => $bulk->setReadStatus(2, [0], true));
    $suite->throws(static fn () => $bulk->setReadStatus(2, [0=>1,2=>2], true));
    $suite->same(1, $bulk->setReadStatus(2, array_fill(0,100,1), false));
    $suite->throws(static fn () => $bulk->setReadStatus(2, array_fill(0,101,1), true));
    $suite->throws(static fn () => $bulk->setReadStatus(3, [1], true));
    $pdo->exec("CREATE TRIGGER bulk_fixture_failure BEFORE UPDATE OF local_read_status ON shared_conversations
        WHEN OLD.id=2 BEGIN SELECT RAISE(ABORT,'bulk_fixture_failure'); END");
    $pdo->beginTransaction();
    $pdo->exec("UPDATE shared_conversations SET session_name='caller change' WHERE id=1");
    $suite->throws(static fn () => $bulk->setReadStatus(2, [1,2], true));
    $suite->true($pdo->inTransaction());
    $suite->same('caller change', $pdo->query('SELECT session_name FROM shared_conversations WHERE id=1')->fetchColumn());
    $suite->same('read', $reader->thread(1,1)['conversation']['current_status']); // inner changes rolled back
    $pdo->commit();
    $pdo->exec('DROP TRIGGER bulk_fixture_failure');
    $suite->same('caller change', $pdo->query('SELECT session_name FROM shared_conversations WHERE id=1')->fetchColumn());
    $pdo->beginTransaction();
    $suite->same(2, $bulk->setReadStatus(2, [1,2], true));
    $suite->true($pdo->inTransaction());
    $pdo->rollBack();
    $suite->same('read', $reader->thread(1,2)['conversation']['current_status']);
    $pdo->exec('DELETE FROM user_numbers WHERE user_id=2 AND sms_number_id=1');
    $suite->throws(static fn () => $bulk->setReadStatus(2, [1,2], true));
    $pdo->exec("INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now'); UPDATE users SET status='disabled' WHERE id=2");
    $suite->throws(static fn () => $bulk->moveToFolder(2, [1,2], 'spam'));
    $pdo->exec("UPDATE users SET status='active' WHERE id=2; INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at)
        VALUES ('+1 (555) 765-4321','example.invalid','alice','bulk collision',1,'now','now')");
    $suite->throws(static fn () => $bulk->setReadStatus(2, [1,2], true));
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared archive unread counts follow current number access and shared state', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('count-shared','count-shared@example.invalid','hash','user','active','now','now'),
        ('count-other','count-other@example.invalid','hash','user','active','now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (2,1,'now','now'),(3,1,'now','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES ('15550003333','example.invalid','alice','private',1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,2,'now'),(2,1,'now');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,last_timestamp,last_status,folder_key,local_deleted_at,created_at,updated_at) VALUES
        (1,1,'count-inbox','example.invalid','15557654321','2026-01-01','unread',NULL,NULL,'now','now'),
        (1,1,'count-spam','example.invalid','15557654321','2026-01-01','unread','spam',NULL,'now','now'),
        (1,1,'count-deleted','example.invalid','15557654321','2026-01-01','unread','deleted',NULL,'now','now'),
        (1,1,'count-read','example.invalid','15557654321','2026-01-01','read',NULL,NULL,'now','now'),
        (1,2,'count-private','example.invalid','15550003333','2026-01-01','unread',NULL,NULL,'now','now'),
        (1,1,'count-custom','example.invalid','15557654321','2026-01-01','unread','custom',NULL,'now','now'),
        (1,1,'count-hidden','example.invalid','15557654321','2026-01-01','unread',NULL,'now','now','now')");
    $counts = new SharedArchiveUnreadCounts($pdo);
    $suite->same(['inbox'=>2,'spam'=>1,'deleted'=>1], $counts->counts(1));
    $suite->same(['inbox'=>1,'spam'=>1,'deleted'=>1], $counts->counts(2));
    $suite->same(['inbox'=>0,'spam'=>0,'deleted'=>0], $counts->counts(3));
    $suite->same(['inbox'=>0,'spam'=>0,'deleted'=>0], $counts->counts(2,2));
    $suite->same(['inbox'=>1,'spam'=>0,'deleted'=>0], $counts->counts(1,2));
    $pdo->beginTransaction();
    (new SharedArchiveReader($pdo))->setReadStatus(2,1,false);
    $suite->same(['inbox'=>0,'spam'=>1,'deleted'=>1], $counts->counts(2));
    $suite->true($pdo->inTransaction());
    $pdo->rollBack();
    $suite->same(['inbox'=>1,'spam'=>1,'deleted'=>1], $counts->counts(2));
    $pdo->exec('DELETE FROM user_numbers WHERE user_id=2 AND sms_number_id=1');
    $suite->same(['inbox'=>0,'spam'=>0,'deleted'=>0], $counts->counts(2));
    $pdo->exec("INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now'); UPDATE users SET status='disabled' WHERE id=2");
    $suite->same(['inbox'=>0,'spam'=>0,'deleted'=>0], $counts->counts(2));
    $pdo->exec("UPDATE users SET status='active' WHERE id=2; INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at)
        VALUES ('+1 (555) 765-4321','example.invalid','alice','count collision',1,'now','now')");
    $suite->same(['inbox'=>0,'spam'=>0,'deleted'=>0], $counts->counts(2));
    $suite->same(['inbox'=>1,'spam'=>0,'deleted'=>0], $counts->counts(1));
    $suite->throws(static fn () => $counts->counts(0));
    $suite->throws(static fn () => $counts->counts(1,0));
    $suite->same(false, $pdo->inTransaction());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared archive unread counts fail closed above the aggregate limit', function () use ($suite): void {
    $pdo = phase4Database();
    $insert = $pdo->prepare("INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,last_timestamp,last_status,created_at,updated_at)
        VALUES (1,1,:session,'example.invalid','15557654321','2026-01-01','unread','now','now')");
    for ($i=0; $i<1001; $i++) $insert->execute([':session'=>'count-limit-'.$i]);
    $counts = new SharedArchiveUnreadCounts($pdo);
    try {
        $counts->counts(1);
        throw new RuntimeException('Expected count limit');
    } catch (HttpException $exception) {
        $suite->same('shared_unread_count_limit', $exception->publicCode);
    }
    $suite->same(false, $pdo->inTransaction());
    $pdo->exec("UPDATE shared_conversations SET local_read_status='read' WHERE provider_session_id='count-limit-0'");
    $suite->same(['inbox'=>1000,'spam'=>0,'deleted'=>0], $counts->counts(1));
});

$suite->run('dormant shared number revocation requires an active super administrator and audits the pair', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('revoke-super','revoke-super@example.invalid','hash','super_admin','active','now','now'),
        ('revoke-user','revoke-user@example.invalid','hash','user','active','now','now'),
        ('revoke-admin','revoke-admin@example.invalid','hash','admin','active','now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (3,1,'now','now'),(4,1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (3,1,'now'),(4,1,'now');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at)
        VALUES (1,1,'revoke-fixture','example.invalid','15557654321','now','now')");
    $service = new SharedNumberRevocation($pdo);
    $reader = new SharedArchiveReader($pdo);
    $suite->true($reader->resolveAccess(3,1) !== null);
    $suite->throws(static fn () => $service->revoke(1,3,1));
    $suite->throws(static fn () => $service->revoke(4,3,1));
    $suite->throws(static fn () => $service->revoke(999,3,1));
    $suite->throws(static fn () => $service->revoke(2,0,1));
    $pdo->exec("UPDATE users SET status='disabled' WHERE id=2");
    $suite->throws(static fn () => $service->revoke(2,3,1));
    $pdo->exec("UPDATE users SET status='active' WHERE id=2");
    $suite->same(true, $service->revoke(2,3,1,'192.0.2.1','fixture agent'));
    $suite->same(null, $reader->resolveAccess(3,1));
    $suite->true($reader->resolveAccess(4,1) !== null);
    $suite->true($reader->resolveAccess(1,1) !== null);
    $suite->same(false, $service->revoke(2,3,1));
    $suite->same(false, $service->revoke(2,999,999));
    $audit = $pdo->query('SELECT actor_user_id,action,entity_type,entity_id,field_name,ip_hash,user_agent_hash FROM audit_log')->fetchAll(PDO::FETCH_ASSOC);
    $suite->same(1, count($audit));
    $suite->same(['actor_user_id'=>2,'action'=>'sms_number.assignment_revoked','entity_type'=>'user_number',
        'entity_id'=>'3:1','field_name'=>'assignment','ip_hash'=>hash('sha256','192.0.2.1'),'user_agent_hash'=>hash('sha256','fixture agent')], $audit[0]);
    $suite->same(1, (int) $pdo->query('SELECT active FROM sms_numbers WHERE id=1')->fetchColumn());
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM shared_conversations')->fetchColumn());
    // Inconsistent memberships do not prevent removal of a stale assignment.
    $pdo->exec('DELETE FROM provider_identity_memberships WHERE user_id=4 AND identity_id=1');
    $suite->same(true, $service->revoke(2,4,1));
    $suite->same(2, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('dormant shared number revocation rolls back if audit fails', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('audit-super','audit-super@example.invalid','hash','super_admin','active','now','now'),
        ('audit-target','audit-target@example.invalid','hash','user','active','now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (3,1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (3,1,'now');
        CREATE TRIGGER revoke_audit_failure BEFORE INSERT ON audit_log
        WHEN NEW.action='sms_number.assignment_revoked' BEGIN SELECT RAISE(ABORT,'fixture_failure'); END");
    $service = new SharedNumberRevocation($pdo);
    $suite->throws(static fn () => $service->revoke(2,3,1));
    $suite->same(false, $pdo->inTransaction());
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE user_id=3 AND sms_number_id=1')->fetchColumn());
    $pdo->beginTransaction();
    $pdo->exec("UPDATE users SET username='caller-change' WHERE id=3");
    $suite->throws(static fn () => $service->revoke(2,3,1));
    $suite->true($pdo->inTransaction());
    $suite->same('caller-change', $pdo->query('SELECT username FROM users WHERE id=3')->fetchColumn());
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE user_id=3 AND sms_number_id=1')->fetchColumn());
    $pdo->commit();
    $pdo->exec('DROP TRIGGER revoke_audit_failure');
    $pdo->beginTransaction();
    $suite->same(true, $service->revoke(2,3,1));
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $pdo->rollBack();
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE user_id=3 AND sms_number_id=1')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('fixture shared number grants require current admin membership and unambiguous active numbers', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('grant-super','grant-super@example.invalid','hash','super_admin','active','now','now'),
        ('grant-user','grant-user@example.invalid','hash','user','active','now','now'),
        ('grant-other','grant-other@example.invalid','hash','admin','active','now','now');
        INSERT INTO provider_identities (ns_user,ns_domain,created_at) VALUES ('bob','second.invalid','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES
        (3,1,'now','now'),(3,2,'now','now'),(4,2,'now','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES
        ('15550004444','second.invalid','bob','second',1,'now','now');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at) VALUES
        (1,1,'grant-first','example.invalid','15557654321','now','now'),
        (2,2,'grant-second','second.invalid','15550004444','now','now')");
    $grant = new SharedNumberGrant($pdo);
    $reader = new SharedArchiveReader($pdo);
    $suite->same(null, $reader->resolveAccess(3,1));
    $suite->throws(static fn () => $grant->grant(1,3,1));
    $suite->throws(static fn () => $grant->grant(4,3,1));
    $suite->throws(static fn () => $grant->grant(2,4,1));
    $suite->throws(static fn () => $grant->grant(2,0,1));
    $pdo->exec("UPDATE users SET status='disabled' WHERE id=2");
    $suite->throws(static fn () => $grant->grant(2,3,1));
    $pdo->exec("UPDATE users SET status='active' WHERE id=2; UPDATE users SET status='disabled' WHERE id=3");
    $suite->throws(static fn () => $grant->grant(2,3,1));
    $pdo->exec("UPDATE users SET status='active' WHERE id=3; UPDATE sms_numbers SET active=0 WHERE id=2");
    $suite->throws(static fn () => $grant->grant(2,3,2));
    $pdo->exec("UPDATE sms_numbers SET active=1 WHERE id=2; INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES
        ('not-a-number','second.invalid','bob','invalid number',1,'now','now'),
        ('+1 (555) 765-4321','example.invalid','alice','collision',0,'now','now')");
    $suite->throws(static fn () => $grant->grant(2,3,3));
    $suite->throws(static fn () => $grant->grant(2,3,1));
    $pdo->exec("DELETE FROM sms_numbers WHERE label='collision'");
    $suite->same(true, $grant->grant(2,3,1,'192.0.2.2','fixture grant'));
    $suite->same(false, $grant->grant(2,3,1));
    $suite->same(true, $grant->grant(2,3,2)); // second membership, without a second legacy link
    $suite->true($reader->resolveAccess(3,1) !== null);
    $suite->true($reader->resolveAccess(3,2) !== null);
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM user_ns_links WHERE user_id=3')->fetchColumn());
    $suite->same(2, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE user_id=3 AND assigned_by=2')->fetchColumn());
    $audit = $pdo->query('SELECT actor_user_id,action,entity_type,entity_id,field_name,ip_hash,user_agent_hash FROM audit_log ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $suite->same(2, count($audit));
    $suite->same(['actor_user_id'=>2,'action'=>'sms_number.assignment_granted','entity_type'=>'user_number','entity_id'=>'3:1',
        'field_name'=>'assignment','ip_hash'=>hash('sha256','192.0.2.2'),'user_agent_hash'=>hash('sha256','fixture grant')], $audit[0]);
    $suite->same('3:2', $audit[1]['entity_id']);
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('fixture shared number grant and audit roll back together', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('grant-audit-super','grant-audit-super@example.invalid','hash','super_admin','active','now','now'),
        ('grant-audit-user','grant-audit-user@example.invalid','hash','user','active','now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (3,1,'now','now');
        CREATE TRIGGER grant_audit_failure BEFORE INSERT ON audit_log
        WHEN NEW.action='sms_number.assignment_granted' BEGIN SELECT RAISE(ABORT,'fixture_failure'); END");
    $grant = new SharedNumberGrant($pdo);
    $suite->throws(static fn () => $grant->grant(2,3,1));
    $suite->same(false, $pdo->inTransaction());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE user_id=3')->fetchColumn());
    $pdo->beginTransaction();
    $pdo->exec("UPDATE users SET username='grant-caller-change' WHERE id=3");
    $suite->throws(static fn () => $grant->grant(2,3,1));
    $suite->true($pdo->inTransaction());
    $suite->same('grant-caller-change', $pdo->query('SELECT username FROM users WHERE id=3')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE user_id=3')->fetchColumn());
    $pdo->commit();
    $pdo->exec('DROP TRIGGER grant_audit_failure');
    $pdo->beginTransaction();
    $suite->same(true, $grant->grant(2,3,1));
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $pdo->rollBack();
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE user_id=3')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('fixture identity membership grants reject latent number access and require an active admin', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('membership-super','membership-super@example.invalid','hash','super_admin','active','now','now'),
        ('membership-target','membership-target@example.invalid','hash','user','active','now','now'),
        ('membership-admin','membership-admin@example.invalid','hash','admin','active','now','now');
        INSERT INTO provider_identities (ns_user,ns_domain,created_at) VALUES ('bob','second.invalid','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (3,2,'now','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES ('15550004444','second.invalid','bob','second',1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (3,1,'stale'),(3,2,'other');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at)
        VALUES (1,1,'membership-fixture','example.invalid','15557654321','now','now')");
    $membership = new SharedIdentityMembershipGrant($pdo);
    $reader = new SharedArchiveReader($pdo);
    $suite->same(null, $reader->resolveAccess(3,1));
    $suite->throws(static fn () => $membership->grant(1,3,1));
    $suite->throws(static fn () => $membership->grant(4,3,1));
    $suite->throws(static fn () => $membership->grant(2,3,999));
    $suite->throws(static fn () => $membership->grant(2,0,1));
    $pdo->exec("UPDATE users SET status='disabled' WHERE id=2");
    $suite->throws(static fn () => $membership->grant(2,3,1));
    $pdo->exec("UPDATE users SET status='active' WHERE id=2; UPDATE users SET status='disabled' WHERE id=3");
    $suite->throws(static fn () => $membership->grant(2,3,1));
    $pdo->exec("UPDATE users SET status='active' WHERE id=3; UPDATE sms_numbers SET active=0 WHERE id=1");
    try {
        $membership->grant(2,3,1);
        throw new RuntimeException('Expected stale assignment refusal');
    } catch (HttpException $exception) {
        $suite->same('membership_stale_assignments', $exception->publicCode);
    }
    $suite->same(null, $reader->resolveAccess(3,1));
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $pdo->exec('DELETE FROM user_numbers WHERE user_id=3 AND sms_number_id=1');
    $suite->same(true, $membership->grant(2,3,1,'192.0.2.3','fixture membership'));
    $suite->same(false, $membership->grant(2,3,1));
    $suite->same(null, $reader->resolveAccess(3,1)); // membership alone does not assign a number
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE user_id=3 AND sms_number_id=2')->fetchColumn());
    $audit = $pdo->query('SELECT actor_user_id,action,entity_type,entity_id,field_name,ip_hash,user_agent_hash FROM audit_log')->fetchAll(PDO::FETCH_ASSOC);
    $suite->same([['actor_user_id'=>2,'action'=>'provider_identity.membership_granted','entity_type'=>'identity_membership',
        'entity_id'=>'3:1','field_name'=>'membership','ip_hash'=>hash('sha256','192.0.2.3'),'user_agent_hash'=>hash('sha256','fixture membership')]], $audit);
    $pdo->exec('UPDATE sms_numbers SET active=1 WHERE id=1');
    $suite->same(true, (new SharedNumberGrant($pdo))->grant(2,3,1));
    $suite->true($reader->resolveAccess(3,1) !== null);
    $suite->same(false, $membership->grant(2,3,1)); // existing grant remains idempotent with assignments
    $suite->same(false, $membership->grant(2,1,1)); // legacy mirrored membership not changed
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('fixture identity membership grant and audit roll back together', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('membership-audit-super','membership-audit-super@example.invalid','hash','super_admin','active','now','now'),
        ('membership-audit-user','membership-audit-user@example.invalid','hash','user','active','now','now');
        CREATE TRIGGER membership_audit_failure BEFORE INSERT ON audit_log
        WHEN NEW.action='provider_identity.membership_granted' BEGIN SELECT RAISE(ABORT,'fixture_failure'); END");
    $membership = new SharedIdentityMembershipGrant($pdo);
    $suite->throws(static fn () => $membership->grant(2,3,1));
    $suite->same(false, $pdo->inTransaction());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM provider_identity_memberships WHERE user_id=3')->fetchColumn());
    $pdo->beginTransaction();
    $pdo->exec("UPDATE users SET username='membership-caller-change' WHERE id=3");
    $suite->throws(static fn () => $membership->grant(2,3,1));
    $suite->true($pdo->inTransaction());
    $suite->same('membership-caller-change', $pdo->query('SELECT username FROM users WHERE id=3')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM provider_identity_memberships WHERE user_id=3')->fetchColumn());
    $pdo->commit();
    $pdo->exec('DROP TRIGGER membership_audit_failure');
    $pdo->beginTransaction();
    $suite->same(true, $membership->grant(2,3,1));
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $pdo->rollBack();
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM provider_identity_memberships WHERE user_id=3')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('fixture identity membership revocation protects legacy links and rejects residual assignments', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('unmember-super','unmember-super@example.invalid','hash','super_admin','active','now','now'),
        ('unmember-user','unmember-user@example.invalid','hash','user','active','now','now'),
        ('unmember-admin','unmember-admin@example.invalid','hash','admin','active','now','now');
        INSERT INTO provider_identities (ns_user,ns_domain,created_at) VALUES ('bob','second.invalid','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (3,1,'now','now'),(3,2,'now','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES ('15550004444','second.invalid','bob','second',1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (3,1,'now'),(3,2,'now');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at)
        VALUES (1,1,'unmember-fixture','example.invalid','15557654321','now','now')");
    $membership = new SharedIdentityMembershipRevocation($pdo);
    $reader = new SharedArchiveReader($pdo);
    $suite->true($reader->resolveAccess(3,1) !== null);
    $suite->throws(static fn () => $membership->revoke(1,3,1));
    $suite->throws(static fn () => $membership->revoke(4,3,1));
    $suite->throws(static fn () => $membership->revoke(2,0,1));
    $pdo->exec("UPDATE users SET status='disabled' WHERE id=2");
    $suite->throws(static fn () => $membership->revoke(2,3,1));
    $pdo->exec("UPDATE users SET status='active' WHERE id=2; UPDATE sms_numbers SET active=0 WHERE id=1");
    try {
        $membership->revoke(2,1,1);
        throw new RuntimeException('Expected legacy link refusal');
    } catch (HttpException $exception) {
        $suite->same('membership_legacy_linked', $exception->publicCode);
    }
    try {
        $membership->revoke(2,3,1);
        throw new RuntimeException('Expected remaining assignment refusal');
    } catch (HttpException $exception) {
        $suite->same('membership_assignments_remain', $exception->publicCode);
    }
    $suite->true($reader->resolveAccess(3,1) !== null); // inactive numbers remain viewable
    $suite->same(false, $membership->revoke(2,999,999));
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $suite->same(true, (new SharedNumberRevocation($pdo))->revoke(2,3,1));
    $suite->same(null, $reader->resolveAccess(3,1));
    $suite->same(true, $membership->revoke(2,3,1,'192.0.2.4','fixture unmember'));
    $suite->same(false, $membership->revoke(2,3,1));
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM provider_identity_memberships WHERE user_id=3 AND identity_id=2')->fetchColumn());
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE user_id=3 AND sms_number_id=2')->fetchColumn());
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM user_ns_links WHERE user_id=1')->fetchColumn());
    $audit = $pdo->query("SELECT actor_user_id,action,entity_type,entity_id,field_name,ip_hash,user_agent_hash FROM audit_log WHERE action='provider_identity.membership_revoked'")->fetch(PDO::FETCH_ASSOC);
    $suite->same(['actor_user_id'=>2,'action'=>'provider_identity.membership_revoked','entity_type'=>'identity_membership',
        'entity_id'=>'3:1','field_name'=>'membership','ip_hash'=>hash('sha256','192.0.2.4'),'user_agent_hash'=>hash('sha256','fixture unmember')], $audit);
    $suite->same(true, (new SharedIdentityMembershipGrant($pdo))->grant(2,3,1));
    $suite->same(null, $reader->resolveAccess(3,1)); // no latent number assignment was restored
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM shared_conversations')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('fixture identity membership revocation and audit roll back together', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('unmember-audit-super','unmember-audit-super@example.invalid','hash','super_admin','active','now','now'),
        ('unmember-audit-user','unmember-audit-user@example.invalid','hash','user','disabled','now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (3,1,'now','now');
        CREATE TRIGGER unmember_audit_failure BEFORE INSERT ON audit_log
        WHEN NEW.action='provider_identity.membership_revoked' BEGIN SELECT RAISE(ABORT,'fixture_failure'); END");
    $membership = new SharedIdentityMembershipRevocation($pdo);
    $suite->throws(static fn () => $membership->revoke(2,3,1));
    $suite->same(false, $pdo->inTransaction());
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM provider_identity_memberships WHERE user_id=3')->fetchColumn());
    $pdo->beginTransaction();
    $pdo->exec("UPDATE users SET username='unmember-caller-change' WHERE id=3");
    $suite->throws(static fn () => $membership->revoke(2,3,1));
    $suite->true($pdo->inTransaction());
    $suite->same('unmember-caller-change', $pdo->query('SELECT username FROM users WHERE id=3')->fetchColumn());
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM provider_identity_memberships WHERE user_id=3')->fetchColumn());
    $pdo->commit();
    $pdo->exec('DROP TRIGGER unmember_audit_failure');
    $pdo->beginTransaction();
    $suite->same(true, $membership->revoke(2,3,1)); // disabled targets may be revoked
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $pdo->rollBack();
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM provider_identity_memberships WHERE user_id=3')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('fixture membership changes fail closed for disabled foreign keys and orphan assignments', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('membership-fk-super','membership-fk-super@example.invalid','hash','super_admin','active','now','now'),
        ('membership-fk-remove','membership-fk-remove@example.invalid','hash','user','active','now','now'),
        ('membership-fk-add','membership-fk-add@example.invalid','hash','user','active','now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (3,1,'now','now')");
    $grant = new SharedIdentityMembershipGrant($pdo);
    $revoke = new SharedIdentityMembershipRevocation($pdo);
    $pdo->exec("PRAGMA foreign_keys=OFF; INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (3,999,'now'),(4,999,'now')");
    $suite->throws(static fn () => $grant->grant(2,4,1));
    $suite->throws(static fn () => $revoke->revoke(2,3,1));
    $suite->same(false, $pdo->inTransaction());
    $pdo->exec('PRAGMA foreign_keys=ON');
    foreach ([static fn () => $grant->grant(2,4,1), static fn () => $revoke->revoke(2,3,1)] as $action) {
        try {
            $action();
            throw new RuntimeException('Expected unresolved assignment refusal');
        } catch (HttpException $exception) {
            $suite->same('membership_unresolved_assignments', $exception->publicCode);
        }
    }
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    $pdo->exec('DELETE FROM user_numbers WHERE sms_number_id=999');
    $suite->same(true, $grant->grant(2,4,1));
    $suite->same(true, $revoke->revoke(2,3,1));
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('membership diagnostics count exact identities and assignment blockers without writes', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('diag-bob','diag-bob@example.invalid','hash','user','active','now','now'),
        ('diag-multi','diag-multi@example.invalid','hash','user','active','now','now'),
        ('diag-disabled','diag-disabled@example.invalid','hash','user','disabled','now','now'),
        ('diag-unmember','diag-unmember@example.invalid','hash','user','active','now','now');
        INSERT INTO user_ns_links (user_id,ns_user,ns_domain,timezone,created_at,updated_at) VALUES (2,'bob','second.invalid','UTC','now','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES ('15550004444','second.invalid','bob','second',0,'now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (3,1,'now','now'),(3,2,'now','now'),(4,1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (3,1,'now'),(3,2,'now'),(5,1,'now');
        DELETE FROM provider_identity_memberships WHERE user_id=1 AND identity_id=1;
        PRAGMA foreign_keys=OFF;
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (3,999,'now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (3,999,'now','now');
        PRAGMA foreign_keys=ON");
    $before = (int) $pdo->query('SELECT total_changes()')->fetchColumn();
    $pdo->exec('PRAGMA query_only=ON');
    $pdo->beginTransaction();
    $result = (new SharedMembershipReadiness($pdo))->inspect();
    $suite->true($pdo->inTransaction());
    $pdo->commit();
    $suite->same([
        'legacy_links'=>2, 'memberships'=>5, 'legacy_links_missing_exact_membership'=>1,
        'memberships_missing_user_or_identity'=>1, 'memberships_for_disabled_users'=>1,
        'secondary_memberships'=>3, 'secondary_with_identity_assignments'=>2,
        'secondary_with_orphan_assignments'=>2, 'secondary_without_assignment_blockers'=>1,
        'assignments'=>5, 'assignments_missing_user_or_number'=>1, 'assignments_without_exact_membership'=>2,
    ], $result);
    $suite->same($before, (int) $pdo->query('SELECT total_changes()')->fetchColumn());
    $suite->true(!str_contains(json_encode($result, JSON_THROW_ON_ERROR), 'diag-multi'));
    $suite->true(!str_contains(json_encode($result, JSON_THROW_ON_ERROR), '15550004444'));
});

$suite->run('shared sync readiness compares direction and naive wall-clock ties without inferring identity', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("INSERT INTO sessions_cache (owner_user_id,ns_domain,session_id,smsani,remote,created_at,updated_at)
        VALUES (1,'example.invalid','wall-a','15557654321','15550002222','now','now'),
               (1,'example.invalid','wall-b','15557654321','','now','now')");
    $insert = $pdo->prepare("INSERT INTO messages (owner_user_id,session_id,ns_message_id,direction,from_num,to_num,occurred_at,created_at,updated_at) VALUES (1,:session,:id,:direction,:from,:to,:time,'now','now')");
    $rows = [
        ['wall-a','wall-1','inbound','15550002222','15557654321','2026-01-02 03:04:05'],
        ['wall-a','wall-2','outbound','15557654321','15550002222','2026-01-02T03:04:05'],
        ['wall-a','wall-3','inbound','15557654321','','2026-01-02 03:04:05'],
        ['wall-a','wall-4','outbound','bad','','2026-99-02 03:04:05'],
        ['wall-b','wall-5','inbound','','15557654321','2026-01-02 03:04:05'],
        ['wall-b','wall-6','outbound','15557654321','15550002222','2026-01-02T03:04:05Z'],
    ];
    foreach ($rows as [$session,$id,$direction,$from,$to,$time]) $insert->execute([':session'=>$session,':id'=>$id,':direction'=>$direction,':from'=>$from,':to'=>$to,':time'=>$time]);
    $before = $pdo->query('SELECT total_changes()')->fetchColumn();
    $pdo->exec('PRAGMA query_only=ON'); $pdo->beginTransaction();
    $counts = (new SharedSyncReadiness($pdo))->inspect(); $pdo->commit();
    $suite->same(4, $counts['naive_wall_time_valid_messages']); $suite->same(1, $counts['naive_wall_time_invalid_messages']);
    $suite->same(1, $counts['naive_wall_time_tied_groups']); $suite->same(3, $counts['naive_wall_time_messages_in_ties']);
    $suite->same(0, $counts['tied_timestamp_groups']);
    $suite->same(3, $counts['inbound_messages']); $suite->same(3, $counts['outbound_messages']);
    $suite->same(1, $counts['inbound_from_empty']); $suite->same(1, $counts['inbound_to_empty']);
    $suite->same(0, $counts['outbound_from_empty']); $suite->same(1, $counts['outbound_to_empty']);
    $suite->same(1, $counts['inbound_from_matches_local']); $suite->same(2, $counts['inbound_to_matches_local']);
    $suite->same(2, $counts['outbound_from_matches_local']); $suite->same(0, $counts['outbound_to_matches_local']);
    $suite->same(1, $counts['inbound_from_matches_remote']); $suite->same(1, $counts['outbound_to_matches_remote']);
    $suite->same(1, $counts['inbound_session_remote_unusable']); $suite->same(1, $counts['outbound_session_remote_unusable']);
    $suite->same($before, $pdo->query('SELECT total_changes()')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared sync writer refuses backfilled legacy timestamps with unknown ordering provenance', function () use ($suite): void {
    $pdo = phase4Database();
    insertPhase5InboundMessage($pdo, 1, 'legacy-sync-order', 'kept', '15550002222', '15557654321', 'example.invalid', '2026-01-02T00:00:00Z');
    $pdo->exec("UPDATE sessions_cache SET last_timestamp='2026-01-02T00:00:00Z' WHERE session_id='phase5-session-legacy-sync-order';
        UPDATE messages SET status_updated_at='2026-01-03T00:00:00Z' WHERE ns_message_id='legacy-sync-order'");
    $identity = (int) $pdo->query("SELECT id FROM provider_identities WHERE ns_user='alice'")->fetchColumn();
    (new SharedHistoryBackfill($pdo))->copy($identity, 'phase5-session-legacy-sync-order');
    $event = ['message_id'=>'legacy-sync-order','direction'=>'inbound','type'=>'sms','text'=>'changed','from_num'=>'15550002222','to_num'=>'15557654321',
        'status'=>'received','status_raw'=>'received','occurred_at'=>'2026-01-02T00:00:00Z','observed_at'=>'2026-01-04T00:00:00Z'];
    $writer = new SharedSyncWriter($pdo);
    $suite->throws(static fn () => $writer->applyMessage($identity,'phase5-session-legacy-sync-order','15557654321',$event));
    $suite->same('kept', $pdo->query("SELECT text FROM shared_messages WHERE ns_message_id='legacy-sync-order'")->fetchColumn());
    $suite->same('kept', $pdo->query("SELECT text FROM messages WHERE ns_message_id='legacy-sync-order'")->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('dormant shared SMS writer refuses updates to tombstoned messages atomically', function () use ($suite): void {
    $pdo = phase4Database();
    $identity = (int) $pdo->query("SELECT id FROM provider_identities WHERE ns_user='alice'")->fetchColumn();
    $pdo->exec("INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at)
        VALUES ($identity,1,'sync-tombstone','example.invalid','15557654321','now','now')");
    $writer = new SharedSyncWriter($pdo);
    $event = ['message_id'=>'deleted-snapshot','direction'=>'inbound','type'=>'sms','text'=>'private original',
        'from_num'=>'15550002222','to_num'=>'15557654321','status'=>'received','status_raw'=>'received',
        'occurred_at'=>'2026-01-01T00:00:00Z','observed_at'=>'2026-01-01T00:00:01Z'];
    $suite->same('inserted', $writer->applyMessage($identity,'sync-tombstone','15557654321',$event));
    $pdo->exec("UPDATE shared_messages SET deleted_at='2026-01-02T00:00:00Z' WHERE ns_message_id='deleted-snapshot'");
    $beforeMessage = $pdo->query("SELECT * FROM shared_messages WHERE ns_message_id='deleted-snapshot'")->fetch(PDO::FETCH_ASSOC);
    $beforeConversation = $pdo->query('SELECT * FROM shared_conversations WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    $new = $event; $new['observed_at']='2026-01-03T00:00:00Z'; $new['text']='must not overwrite';
    $old = $event; $old['observed_at']='2025-12-31T00:00:00Z';
    foreach ([$event,$new,$old] as $snapshot) {
        $suite->throws(static fn () => $writer->applyMessage($identity,'sync-tombstone','15557654321',$snapshot));
        $suite->same(false, $pdo->inTransaction());
        $suite->same($beforeMessage, $pdo->query("SELECT * FROM shared_messages WHERE ns_message_id='deleted-snapshot'")->fetch(PDO::FETCH_ASSOC));
        $suite->same($beforeConversation, $pdo->query('SELECT * FROM shared_conversations WHERE id=1')->fetch(PDO::FETCH_ASSOC));
    }
    $later = $event; $later['message_id']='separate-active'; $later['occurred_at']='2026-01-04T00:00:00Z'; $later['observed_at']='2026-01-04T00:00:01Z';
    $suite->same('inserted', $writer->applyMessage($identity,'sync-tombstone','15557654321',$later));
    $suite->same($beforeMessage, $pdo->query("SELECT * FROM shared_messages WHERE ns_message_id='deleted-snapshot'")->fetch(PDO::FETCH_ASSOC));
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM smtp_notifications')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('dormant shared SMS writer handles duplicate stale and isolated events without modifying legacy data', function () use ($suite): void {
    $pdo = phase4Database();
    $identity = (int) $pdo->query("SELECT id FROM provider_identities WHERE ns_user='alice'")->fetchColumn();
    $pdo->exec("INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,last_timestamp,last_mesg,last_status,local_read_status,folder_key,created_at,updated_at)
        VALUES ($identity,1,'sync-writer','example.invalid','15557654321','2026-01-01T00:00:00Z','old','read','read','spam','now','now')");
    $writer = new SharedSyncWriter($pdo);
    $event = ['message_id'=>'sync-new','direction'=>'inbound','type'=>'sms','text'=>'new preview','from_num'=>'15550002222','to_num'=>'15557654321',
        'status'=>'received','status_raw'=>'received','occurred_at'=>'2026-01-02T00:00:00Z','observed_at'=>'2026-01-03T00:00:00Z'];
    $suite->same('inserted', $writer->applyMessage($identity,'sync-writer','+1 (555) 765-4321',$event));
    $conversation = $pdo->query('SELECT * FROM shared_conversations WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    $suite->same('new preview', $conversation['last_mesg']); $suite->same('unread', $conversation['last_status']);
    $suite->same(null, $conversation['local_read_status']); $suite->same('spam', $conversation['folder_key']);
    $pdo->exec("UPDATE shared_conversations SET local_read_status='read' WHERE id=1");
    $suite->same('duplicate', $writer->applyMessage($identity,'sync-writer','15557654321',$event));
    $suite->same('read', $pdo->query('SELECT local_read_status FROM shared_conversations WHERE id=1')->fetchColumn());
    $old = $event; $old['message_id']='sync-old'; $old['text']='old backfill'; $old['occurred_at']='2025-12-01T00:00:00Z';
    $suite->same('inserted', $writer->applyMessage($identity,'sync-writer','15557654321',$old));
    $suite->same('new preview', $pdo->query('SELECT last_mesg FROM shared_conversations WHERE id=1')->fetchColumn());
    $suite->same('read', $pdo->query('SELECT local_read_status FROM shared_conversations WHERE id=1')->fetchColumn());
    $update = $event; $update['text']='corrected preview'; $update['status']='read'; $update['status_raw']='read'; $update['observed_at']='2026-01-04T00:00:00Z';
    $suite->same('updated', $writer->applyMessage($identity,'sync-writer','15557654321',$update));
    $suite->same('corrected preview', $pdo->query('SELECT last_mesg FROM shared_conversations WHERE id=1')->fetchColumn());
    $suite->same('read', $pdo->query('SELECT local_read_status FROM shared_conversations WHERE id=1')->fetchColumn());
    $suite->same('stale', $writer->applyMessage($identity,'sync-writer','15557654321',$event));
    $conflict = $update; $conflict['text']='conflict';
    $suite->throws(static fn () => $writer->applyMessage($identity,'sync-writer','15557654321',$conflict));
    $invalid = $event; $invalid['message_id']='wrong-number'; $invalid['to_num']='15550009999';
    $suite->throws(static fn () => $writer->applyMessage($identity,'sync-writer','15557654321',$invalid));
    $invalid = $event; $invalid['message_id']='mms'; $invalid['type']='mms';
    $suite->throws(static fn () => $writer->applyMessage($identity,'sync-writer','15557654321',$invalid));
    $sent = $event; $sent['message_id']='sync-sent'; $sent['direction']='outbound'; $sent['from_num']='15557654321'; $sent['to_num']='15550002222'; $sent['text']='outbound'; $sent['occurred_at']='2026-01-05T00:00:00Z'; $sent['observed_at']='2026-01-06T00:00:00Z';
    $suite->same('inserted', $writer->applyMessage($identity,'sync-writer','15557654321',$sent));
    $suite->same('read', $pdo->query('SELECT local_read_status FROM shared_conversations WHERE id=1')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM smtp_notifications')->fetchColumn());
    $pdo->exec("UPDATE shared_messages SET status_updated_at=NULL WHERE ns_message_id='sync-new'");
    $suite->throws(static fn () => $writer->applyMessage($identity,'sync-writer','15557654321',$update));
    $suite->same('corrected preview', $pdo->query("SELECT text FROM shared_messages WHERE ns_message_id='sync-new'")->fetchColumn());
    $pdo->exec("INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,created_at,updated_at) VALUES ($identity,1,'other-sync','example.invalid','now','now')");
    $suite->throws(static fn () => $writer->applyMessage($identity,'other-sync','15557654321',$event));
    $pdo->exec("UPDATE shared_conversations SET last_timestamp='ambiguous' WHERE id=1");
    $invalid = $event; $invalid['message_id']='rollback-on-bad-time';
    $suite->throws(static fn () => $writer->applyMessage($identity,'sync-writer','15557654321',$invalid));
    $suite->same(0, (int) $pdo->query("SELECT COUNT(*) FROM shared_messages WHERE ns_message_id='rollback-on-bad-time'")->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('dormant shared SMS writer refuses ambiguous ordering and conflicting addresses', function () use ($suite): void {
    $pdo = phase4Database();
    $identity = (int) $pdo->query("SELECT id FROM provider_identities WHERE ns_user='alice'")->fetchColumn();
    $pdo->exec("INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,last_timestamp,last_mesg,last_status,local_read_status,local_deleted_at,folder_key,created_at,updated_at)
        VALUES ($identity,1,'sync-safety','example.invalid','15557654321','2026-01-01T00:00:00Z','original','read','read','deleted','spam','now','now')");
    $writer = new SharedSyncWriter($pdo);
    $event = ['message_id'=>'safety-one','direction'=>'inbound','type'=>'sms','text'=>'one','from_num'=>'15550002222','to_num'=>'15557654321',
        'status'=>'received','status_raw'=>'received','occurred_at'=>'2026-01-02T00:00:00Z','observed_at'=>'2026-01-03T00:00:00Z'];
    $suite->same('inserted', $writer->applyMessage($identity,'sync-safety','15557654321',$event));
    $pdo->exec("UPDATE shared_conversations SET local_read_status='read' WHERE id=1");
    $tied = $event; $tied['message_id']='safety-tie'; $tied['text']='tie';
    $suite->throws(static fn () => $writer->applyMessage($identity,'sync-safety','15557654321',$tied));
    $suite->same(0, (int) $pdo->query("SELECT COUNT(*) FROM shared_messages WHERE ns_message_id='safety-tie'")->fetchColumn());
    $suite->same('one', $pdo->query('SELECT last_mesg FROM shared_conversations WHERE id=1')->fetchColumn());
    $suite->same('read', $pdo->query('SELECT local_read_status FROM shared_conversations WHERE id=1')->fetchColumn());
    $suite->same('deleted', $pdo->query('SELECT local_deleted_at FROM shared_conversations WHERE id=1')->fetchColumn());
    $suite->same('spam', $pdo->query('SELECT folder_key FROM shared_conversations WHERE id=1')->fetchColumn());
    $changed = $event; $changed['from_num']='15550003333'; $changed['observed_at']='2026-01-04T00:00:00Z';
    $suite->throws(static fn () => $writer->applyMessage($identity,'sync-safety','15557654321',$changed));
    $invalid = $event; $invalid['message_id']='bad-remote'; $invalid['from_num']='not-a-phone';
    $suite->throws(static fn () => $writer->applyMessage($identity,'sync-safety','15557654321',$invalid));
    $changed['from_num']='+1 (555) 000-2222'; $changed['text']='corrected';
    $suite->same('updated', $writer->applyMessage($identity,'sync-safety','15557654321',$changed));
    $suite->same('corrected', $pdo->query('SELECT last_mesg FROM shared_conversations WHERE id=1')->fetchColumn());
    // A pre-existing tie (for example imported history) is not a safe preview target.
    $pdo->exec("INSERT INTO shared_messages (conversation_id,ns_message_id,direction,type,occurred_at,created_at,updated_at) VALUES (1,'imported-tie','inbound','sms','2026-01-02T00:00:00Z','now','now')");
    $changed['text']='new correction'; $changed['observed_at']='2026-01-05T00:00:00Z';
    $suite->same('updated', $writer->applyMessage($identity,'sync-safety','15557654321',$changed));
    $suite->same('corrected', $pdo->query('SELECT last_mesg FROM shared_conversations WHERE id=1')->fetchColumn());
    $suite->same('new correction', $pdo->query("SELECT text FROM shared_messages WHERE ns_message_id='safety-one'")->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('dormant shared sync guard rejects cross-identity and provider message collisions', function () use ($suite): void {
    $pdo = phase4Database();
    $message = insertPhase5InboundMessage($pdo, 1, 'sync-existing', 'private', '15550002222', '15557654321');
    $identity = (int) $pdo->query("SELECT id FROM provider_identities WHERE ns_user='alice'")->fetchColumn();
    (new SharedHistoryBackfill($pdo))->copy($identity, 'phase5-session-sync-existing');
    $other = insertPhase5Owner($pdo,'sync-other','sync-other@example.invalid','bob','other.invalid','15550009999');
    insertPhase5InboundMessage($pdo, $other, 'sync-foreign', 'secret', '15550002222', '15550009999','other.invalid');
    $otherIdentity = (int) $pdo->query("SELECT id FROM provider_identities WHERE ns_user='bob'")->fetchColumn();
    $pdo->exec("INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,smsani,created_at,updated_at) VALUES ($otherIdentity,2,'phase5-session-sync-existing','other.invalid','15550009999','now','now');
        INSERT INTO shared_messages (conversation_id,ns_message_id,direction,text,occurred_at,created_at,updated_at) VALUES (2,'sync-other-shared','inbound','secret','now','now','now')");
    $guard = new SharedSyncGuard($pdo);
    $suite->throws(static fn () => $guard->message($identity,'phase5-session-sync-existing','15557654321','sync-existing'));
    $pdo->beginTransaction();
    $suite->same(['conversation_id'=>1,'sms_number_id'=>1], $guard->conversation($identity,'phase5-session-sync-existing','+1 (555) 765-4321'));
    $suite->same(['conversation_id'=>1,'sms_number_id'=>1,'message_id'=>1], $guard->message($identity,'phase5-session-sync-existing','5557654321','sync-existing'));
    $suite->same(['conversation_id'=>1,'sms_number_id'=>1,'message_id'=>null], $guard->message($identity,'phase5-session-sync-existing','15557654321','sync-new'));
    $pdo->exec("INSERT INTO messages (owner_user_id,session_id,ns_message_id,direction,occurred_at,created_at,updated_at) VALUES (1,'phase5-session-sync-existing','sync-pending-legacy','inbound','now','now','now')");
    $suite->same(null, $guard->message($identity,'phase5-session-sync-existing','15557654321','sync-pending-legacy')); // same-session legacy row was not migrated
    $suite->same(null, $guard->message($identity,'phase5-session-sync-existing','15557654321','sync-foreign')); // legacy-only collision
    $suite->same(null, $guard->message($identity,'phase5-session-sync-existing','15557654321','sync-other-shared')); // canonical collision
    $suite->same(null, $guard->conversation($identity,'phase5-session-sync-existing','15550009999'));
    $suite->same(null, $guard->conversation($otherIdentity,'phase5-session-sync-existing','15557654321'));
    $suite->same(['conversation_id'=>2,'sms_number_id'=>2], $guard->conversation($otherIdentity,'phase5-session-sync-existing','15550009999'));
    $suite->same(null, $guard->message($identity,'phase5-session-sync-existing','15557654321',''));
    $pdo->exec("INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES ('5557654321','example.invalid','alice','',1,'now','now')");
    $suite->same(null, $guard->conversation($identity,'phase5-session-sync-existing','15557654321')); // ambiguous normalized numbers
    $pdo->exec("DELETE FROM sms_numbers WHERE ns_number='5557654321'; UPDATE sms_numbers SET active=0 WHERE id=1");
    $suite->same(['conversation_id'=>1,'sms_number_id'=>1], $guard->conversation($identity,'phase5-session-sync-existing','15557654321')); // inactive numbers still reconcile history
    $pdo->exec("UPDATE shared_messages SET legacy_message_id=NULL WHERE ns_message_id='sync-existing'");
    $suite->same(null, $guard->message($identity,'phase5-session-sync-existing','15557654321','sync-existing'));
    $pdo->rollBack();
    $suite->same('private', $pdo->query('SELECT text FROM messages WHERE id=' . $message)->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared history comparison detects missing changed and extra database records without writing', function () use ($suite): void {
    $pdo = phase4Database();
    (new Seeder())->seedFirstUser($pdo, 1);
    $message = insertPhase5InboundMessage($pdo, 1, 'compare-message', 'private text', '15550002222', '15557654321');
    $pdo->exec("UPDATE sessions_cache SET local_read_status='unread' WHERE session_id='phase5-session-compare-message';
        INSERT INTO session_folder (owner_user_id,session_id,folder_id,updated_at) SELECT 1,'phase5-session-compare-message',id,'now' FROM folders WHERE owner_user_id=1 AND folder_key='spam';
        INSERT INTO smtp_notifications (owner_user_id,message_id,status,next_attempt_at,created_at,updated_at) VALUES (1,$message,'sent','now','now','now')");
    $comparison = new SharedHistoryComparison($pdo);
    $initial = $comparison->inspect();
    $suite->same(1, $initial['missing_sessions']);
    $suite->same(1, $initial['missing_messages']);
    $suite->same(1, $initial['missing_notifications']);
    $identity = (int) $pdo->query("SELECT id FROM provider_identities WHERE ns_user='alice'")->fetchColumn();
    (new SharedHistoryBackfill($pdo))->copy($identity, 'phase5-session-compare-message');
    $pdo->exec('PRAGMA query_only=ON'); $pdo->beginTransaction();
    $clean = $comparison->inspect();
    foreach (['missing_sessions','extra_sessions','changed_sessions','missing_messages','extra_messages','changed_messages','missing_notifications','extra_notifications','changed_notifications','unresolved_or_mismatched_identity'] as $key) $suite->same(0, $clean[$key]);
    $suite->same($clean, $comparison->inspect());
    $suite->true(!str_contains((string) json_encode($clean), 'private text'));
    $suite->throws(static fn () => $pdo->exec('DELETE FROM messages'));
    $pdo->commit(); $pdo->exec('PRAGMA query_only=OFF');
    $pdo->exec("UPDATE sessions_cache SET local_read_status='read' WHERE id=1; UPDATE messages SET text='new text' WHERE id=$message; UPDATE smtp_notifications SET status='failed' WHERE message_id=$message");
    $changed = $comparison->inspect();
    $suite->same(1, $changed['changed_sessions']);
    $suite->same(1, $changed['changed_messages']);
    $suite->same(1, $changed['changed_notifications']);
    $pdo->exec("DELETE FROM messages WHERE id=$message; DELETE FROM sessions_cache WHERE id=1");
    $extra = $comparison->inspect();
    $suite->same(1, $extra['extra_sessions']);
    $suite->same(1, $extra['extra_messages']);
    $suite->same(1, $extra['extra_notifications']);
});

$suite->run('shared history comparison detects media link metadata drift and unsupported jobs', function () use ($suite): void {
    $pdo = phase4Database();
    $message = insertPhase5InboundMessage($pdo, 1, 'compare-media', 'body', '15550002222', '15557654321');
    $identity = (int) $pdo->query("SELECT id FROM provider_identities WHERE ns_user='alice'")->fetchColumn();
    (new SharedHistoryBackfill($pdo))->copy($identity, 'phase5-session-compare-media');
    $pdo->exec("INSERT INTO media (owner_user_id,message_id,original_name,mime_type,extension,original_path,original_size,sha256,created_at) VALUES (1,$message,'file.jpg','image/jpeg','jpg','missing',1,'hash','now');
        INSERT INTO message_media (owner_user_id,message_id,media_id,created_at) VALUES (1,$message,1,'link-time')");
    $comparison = new SharedHistoryComparison($pdo);
    $missing = $comparison->inspect();
    $suite->same(1, $missing['missing_media']);
    $suite->same(2, $missing['missing_media_links']);
    $pdo->exec("INSERT INTO shared_media_archive (legacy_media_id,original_name,mime_type,extension,original_size,compressed_size,width,height,sha256,created_at,expires_at)
        SELECT id,original_name,mime_type,extension,original_size,compressed_size,width,height,sha256,created_at,expires_at FROM media WHERE id=1;
        INSERT INTO shared_media_archive_links (shared_media_id,shared_message_id,link_kind,linked_at) VALUES (1,1,'direct',NULL),(1,1,'linked','link-time')");
    $clean = $comparison->inspect();
    $suite->same(0, $clean['missing_media']); $suite->same(0, $clean['missing_media_links']);
    $suite->same(0, $clean['changed_media']); $suite->same(0, $clean['changed_media_links']);
    $pdo->exec("UPDATE media SET original_name='changed.jpg' WHERE id=1; UPDATE message_media SET created_at='changed' WHERE media_id=1;
        INSERT INTO message_media_import_attempts (owner_user_id,message_id,attempted_at,result) VALUES (1,$message,'now','pending')");
    $changed = $comparison->inspect();
    $suite->same(1, $changed['changed_media']); $suite->same(1, $changed['changed_media_links']);
    $suite->same(1, $changed['source_media_import_attempts']);
    $pdo->exec("DELETE FROM message_media WHERE media_id=1; DELETE FROM media WHERE id=1");
    $extra = $comparison->inspect();
    $suite->same(1, $extra['extra_media']); $suite->same(2, $extra['extra_media_links']);
});

$suite->run('dormant backfill preserves scheduled job snapshots and relationships without sending', function () use ($suite): void {
    $pdo = phase4Database();
    $message = insertPhase5InboundMessage($pdo, 1, 'scheduled-dep', 'private history', '15550002222', '15557654321');
    $pdo->exec("INSERT INTO scheduled_messages (owner_user_id,sms_number,recipient_number,body,scheduled_at,timezone,status,attempts,claim_token,session_id,source_message_id,message_id,created_at,updated_at)
        VALUES (1,'15557654321','15550002222','private reply','2026-01-02T00:00:00Z','UTC','claimed',2,'token','phase5-session-scheduled-dep',$message,$message,'created','updated');
        INSERT INTO auto_reply_events (owner_user_id,message_id,sms_number,remote_number,event_kind,scheduled_message_id,status,created_at,updated_at)
        VALUES (1,$message,'15557654321','15550002222','auto_reply',1,'queued','created','updated')");
    $job = $pdo->query('SELECT * FROM scheduled_messages WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    $event = $pdo->query('SELECT * FROM auto_reply_events')->fetch(PDO::FETCH_ASSOC);
    $comparison = new SharedHistoryComparison($pdo);
    $initial = $comparison->inspect();
    $suite->same(1, $initial['missing_scheduled_snapshots']);
    $suite->same(1, $initial['missing_scheduled_session_links']);
    $suite->same(3, $initial['missing_scheduled_message_links']);
    $identity = (int) $pdo->query("SELECT id FROM provider_identities WHERE ns_user='alice'")->fetchColumn();
    $backfill = new SharedHistoryBackfill($pdo);
    $backfill->copy($identity, 'phase5-session-scheduled-dep');
    $backfill->copy($identity, 'phase5-session-scheduled-dep');
    $suite->same($job, $pdo->query('SELECT * FROM scheduled_messages WHERE id=1')->fetch(PDO::FETCH_ASSOC));
    $suite->same($event, $pdo->query('SELECT * FROM auto_reply_events')->fetch(PDO::FETCH_ASSOC));
    $archive = $pdo->query('SELECT * FROM shared_scheduled_archive')->fetch(PDO::FETCH_ASSOC);
    $suite->same($job, json_decode((string) $archive['snapshot_json'], true, 512, JSON_THROW_ON_ERROR));
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM shared_scheduled_conversation_links')->fetchColumn());
    $suite->same(3, (int) $pdo->query('SELECT COUNT(*) FROM shared_scheduled_message_links')->fetchColumn());
    $suite->same(1, (int) $pdo->query("SELECT legacy_event_id FROM shared_scheduled_message_links WHERE relation='automation'")->fetchColumn());
    $result = $comparison->inspect();
    foreach (['missing_scheduled_snapshots','changed_scheduled_snapshots','extra_scheduled_snapshots','missing_scheduled_session_links','extra_scheduled_session_links','missing_scheduled_message_links','extra_scheduled_message_links','changed_automation_events'] as $field) $suite->same(0, $result[$field]);
    $suite->same(1, $result['scheduled_history_references']); // still blocks cutover
    $suite->same(1, $result['automation_scheduled_dependencies']);
    $pdo->exec("UPDATE scheduled_messages SET status='sent',sent_at='later' WHERE id=1");
    $suite->same(1, $comparison->inspect()['changed_scheduled_snapshots']);
    $suite->throws(static fn () => $backfill->copy($identity, 'phase5-session-scheduled-dep'));
    $suite->same('claimed', json_decode((string) $pdo->query('SELECT snapshot_json FROM shared_scheduled_archive')->fetchColumn(), true)['status']);
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('scheduled archive connects a single job to two source conversations without duplicates', function () use ($suite): void {
    $pdo = phase4Database();
    $first = insertPhase5InboundMessage($pdo, 1, 'job-origin', 'origin', '15550002222', '15557654321');
    $second = insertPhase5InboundMessage($pdo, 1, 'job-result', 'result', '15550002222', '15557654321');
    $pdo->exec("INSERT INTO scheduled_messages (owner_user_id,sms_number,recipient_number,body,scheduled_at,timezone,status,session_id,source_message_id,message_id,created_at,updated_at)
        VALUES (1,'15557654321','15550002222','reply','now','UTC','sent','phase5-session-job-origin',$first,$second,'now','now')");
    $identity = (int) $pdo->query("SELECT id FROM provider_identities WHERE ns_user='alice'")->fetchColumn();
    $backfill = new SharedHistoryBackfill($pdo);
    $backfill->copy($identity, 'phase5-session-job-origin');
    $suite->same(1, (new SharedHistoryComparison($pdo))->inspect()['missing_scheduled_message_links']);
    $backfill->copy($identity, 'phase5-session-job-result');
    $backfill->copy($identity, 'phase5-session-job-origin');
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM shared_scheduled_archive')->fetchColumn());
    $suite->same(2, (int) $pdo->query('SELECT COUNT(*) FROM shared_scheduled_message_links')->fetchColumn());
    $suite->same(0, (new SharedHistoryComparison($pdo))->inspect()['missing_scheduled_message_links']);
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('scheduled archive migration leaves live jobs unchanged', function () use ($suite): void {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys=ON'); $pdo->exec('CREATE TABLE schema_migrations (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
    $files = glob(dirname(__DIR__) . '/database/migrations/*.sql') ?: []; sort($files, SORT_STRING);
    foreach (array_slice($files,0,22) as $file) {
        $pdo->exec((string) file_get_contents($file));
        $pdo->prepare("INSERT INTO schema_migrations (version,applied_at) VALUES (:version,'now')")->execute([':version'=>basename($file)]);
    }
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES ('scheduled-owner','scheduled-owner@example.invalid','hash','user','active','now','now');
        INSERT INTO scheduled_messages (owner_user_id,sms_number,recipient_number,body,scheduled_at,timezone,status,created_at,updated_at) VALUES (1,'15557654321','15550002222','keep body','now','UTC','queued','now','now')");
    $job = $pdo->query('SELECT * FROM scheduled_messages')->fetch(PDO::FETCH_ASSOC);
    (new Migrator())->migrate($pdo, dirname(__DIR__) . '/database/migrations');
    $suite->same($job, $pdo->query('SELECT * FROM scheduled_messages')->fetch(PDO::FETCH_ASSOC));
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shared_scheduled_archive')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('dormant backfill preserves import attempts and unscheduled automation snapshots', function () use ($suite): void {
    $pdo = phase4Database();
    $message = insertPhase5InboundMessage($pdo, 1, 'dependency-test', 'private', '15550002222', '15557654321');
    $pdo->exec("INSERT INTO message_media_import_attempts (owner_user_id,message_id,attempted_at,result) VALUES (1,$message,'attempt','imported');
        INSERT INTO auto_reply_events (owner_user_id,message_id,sms_number,remote_number,event_kind,status,detail_code,created_at,updated_at) VALUES (1,$message,'15557654321','15550002222','no_match','no_match','detail','created','updated')");
    $attemptBefore = $pdo->query('SELECT * FROM message_media_import_attempts')->fetch(PDO::FETCH_ASSOC);
    $eventBefore = $pdo->query('SELECT * FROM auto_reply_events')->fetch(PDO::FETCH_ASSOC);
    $identity = (int) $pdo->query("SELECT id FROM provider_identities WHERE ns_user='alice'")->fetchColumn();
    $backfill = new SharedHistoryBackfill($pdo);
    $backfill->copy($identity, 'phase5-session-dependency-test');
    $backfill->copy($identity, 'phase5-session-dependency-test');
    $suite->same($attemptBefore, $pdo->query('SELECT * FROM message_media_import_attempts')->fetch(PDO::FETCH_ASSOC));
    $suite->same($eventBefore, $pdo->query('SELECT * FROM auto_reply_events')->fetch(PDO::FETCH_ASSOC));
    $attempt = $pdo->query('SELECT * FROM shared_media_import_archive')->fetch(PDO::FETCH_ASSOC);
    $event = $pdo->query('SELECT * FROM shared_automation_archive')->fetch(PDO::FETCH_ASSOC);
    $suite->same('attempt', $attempt['attempted_at']); $suite->same('imported', $attempt['result']);
    $suite->same('no_match', $event['event_kind']); $suite->same('detail', $event['detail_code']);
    $suite->same(null, $event['legacy_scheduled_message_id']);
    $comparison = new SharedHistoryComparison($pdo);
    $result = $comparison->inspect();
    foreach (['missing_media_import_attempts','extra_media_import_attempts','changed_media_import_attempts','missing_automation_events','extra_automation_events','changed_automation_events','automation_scheduled_dependencies'] as $field) $suite->same(0, $result[$field]);
    $pdo->exec("UPDATE message_media_import_attempts SET result='rejected' WHERE message_id=$message; UPDATE auto_reply_events SET detail_code='changed' WHERE message_id=$message");
    $result = $comparison->inspect();
    $suite->same(1, $result['changed_media_import_attempts']); $suite->same(1, $result['changed_automation_events']);
    $suite->throws(static fn () => $backfill->copy($identity, 'phase5-session-dependency-test'));
    $suite->same('imported', $pdo->query('SELECT result FROM shared_media_import_archive')->fetchColumn());
    $suite->same('detail', $pdo->query('SELECT detail_code FROM shared_automation_archive')->fetchColumn());
    $pdo->exec('DELETE FROM message_media_import_attempts; DELETE FROM auto_reply_events');
    $result = $comparison->inspect();
    $suite->same(1, $result['extra_media_import_attempts']); $suite->same(1, $result['extra_automation_events']);
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('dependency archive migration leaves live import and automation records unchanged', function () use ($suite): void {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys=ON'); $pdo->exec('CREATE TABLE schema_migrations (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
    $files = glob(dirname(__DIR__) . '/database/migrations/*.sql') ?: []; sort($files, SORT_STRING);
    foreach (array_slice($files,0,21) as $file) {
        $pdo->exec((string) file_get_contents($file));
        $pdo->prepare("INSERT INTO schema_migrations (version,applied_at) VALUES (:version,'now')")->execute([':version'=>basename($file)]);
    }
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES ('dep-owner','dep-owner@example.invalid','hash','user','active','now','now');
        INSERT INTO sessions_cache (owner_user_id,ns_domain,session_id,created_at,updated_at) VALUES (1,'example.invalid','dependency','now','now');
        INSERT INTO messages (owner_user_id,session_id,ns_message_id,direction,occurred_at,created_at,updated_at) VALUES (1,'dependency','dependency-message','inbound','now','now','now');
        INSERT INTO message_media_import_attempts (owner_user_id,message_id,attempted_at,result) VALUES (1,1,'now','pending');
        INSERT INTO auto_reply_events (owner_user_id,message_id,sms_number,remote_number,event_kind,status,created_at,updated_at) VALUES (1,1,'15557654321','15550002222','no_match','no_match','now','now')");
    $attempt = $pdo->query('SELECT * FROM message_media_import_attempts')->fetch(PDO::FETCH_ASSOC);
    $event = $pdo->query('SELECT * FROM auto_reply_events')->fetch(PDO::FETCH_ASSOC);
    (new Migrator())->migrate($pdo, dirname(__DIR__) . '/database/migrations');
    $suite->same($attempt, $pdo->query('SELECT * FROM message_media_import_attempts')->fetch(PDO::FETCH_ASSOC));
    $suite->same($event, $pdo->query('SELECT * FROM auto_reply_events')->fetch(PDO::FETCH_ASSOC));
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shared_media_import_archive')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shared_automation_archive')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('dormant shared history backfill copies one clean conversation atomically without changing source', function () use ($suite): void {
    $pdo = phase4Database();
    (new Seeder())->seedFirstUser($pdo, 1);
    $messageId = insertPhase5InboundMessage($pdo, 1, 'backfill-message', 'retain body', '15550002222', '15557654321');
    $pdo->exec("UPDATE sessions_cache SET local_read_status='unread', local_deleted_at='local', remote_deleted_at='remote',last_status='read' WHERE session_id='phase5-session-backfill-message';
        UPDATE messages SET deleted_at='deleted', status_updated_at='status-time' WHERE id=$messageId;
        INSERT INTO session_folder (owner_user_id,session_id,folder_id,updated_at) SELECT 1,'phase5-session-backfill-message',id,'now' FROM folders WHERE owner_user_id=1 AND folder_key='spam'");
    $identity = (int) $pdo->query("SELECT id FROM provider_identities WHERE ns_user='alice'")->fetchColumn();
    $sessionBefore = $pdo->query('SELECT * FROM sessions_cache')->fetch(PDO::FETCH_ASSOC);
    $messageBefore = $pdo->query('SELECT * FROM messages')->fetch(PDO::FETCH_ASSOC);
    $backfill = new SharedHistoryBackfill($pdo);
    $suite->same(['conversation_id'=>1,'messages'=>1,'existing'=>false], $backfill->copy($identity, 'phase5-session-backfill-message'));
    $suite->same(['conversation_id'=>1,'messages'=>1,'existing'=>true], $backfill->copy($identity, 'phase5-session-backfill-message'));
    $suite->same($sessionBefore, $pdo->query('SELECT * FROM sessions_cache')->fetch(PDO::FETCH_ASSOC));
    $suite->same($messageBefore, $pdo->query('SELECT * FROM messages')->fetch(PDO::FETCH_ASSOC));
    $target = $pdo->query('SELECT * FROM shared_conversations')->fetch(PDO::FETCH_ASSOC);
    $copiedMessage = $pdo->query('SELECT * FROM shared_messages')->fetch(PDO::FETCH_ASSOC);
    $suite->same('spam', $target['folder_key']);
    foreach (['local_read_status','local_deleted_at','remote_deleted_at','last_status','smsani'] as $key) $suite->same($sessionBefore[$key], $target[$key]);
    foreach (['text','direction','status','status_updated_at','deleted_at','occurred_at'] as $key) $suite->same($messageBefore[$key], $copiedMessage[$key]);
    $suite->same($messageId, (int) $copiedMessage['legacy_message_id']);
    $pdo->exec("UPDATE messages SET text='changed after copy' WHERE id=$messageId");
    $suite->throws(static fn () => $backfill->copy($identity, 'phase5-session-backfill-message'));
    $suite->same('retain body', $pdo->query('SELECT text FROM shared_messages')->fetchColumn());
    $suite->same(false, $pdo->inTransaction());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('dormant history backfill coordinates media and rolls back database on staged file failure', function () use ($suite): void {
    $pdo = phase4Database();
    $message = insertPhase5InboundMessage($pdo, 1, 'integrated-mms', 'body', '15550002222', '15557654321');
    $pdo->exec("INSERT INTO smtp_notifications (owner_user_id,message_id,status,next_attempt_at,created_at,updated_at) VALUES (1,$message,'sent','now','now','now')");
    $identity = (int) $pdo->query("SELECT id FROM provider_identities WHERE ns_user='alice'")->fetchColumn();
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sms-integrated-test-' . bin2hex(random_bytes(8));
    $source = $root . DIRECTORY_SEPARATOR . 'source'; $stage = $root . DIRECTORY_SEPARATOR . 'stage';
    $sourceDir = $source . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . '1';
    if (!mkdir($sourceDir,0700,true) || !mkdir($stage,0700,true)) throw new RuntimeException('Could not create fixture.');
    $remove = static function (string $path) use (&$remove): void {
        if (is_dir($path) && !is_link($path)) { foreach (scandir($path) ?: [] as $entry) if ($entry!=='.' && $entry!=='..') $remove($path . DIRECTORY_SEPARATOR . $entry); @rmdir($path); } else @unlink($path);
    };
    try {
        $insert = $pdo->prepare("INSERT INTO media (owner_user_id,message_id,original_name,mime_type,extension,original_path,compressed_path,thumbnail_path,original_size,compressed_size,sha256,created_at) VALUES (1,:message,'image.jpg','image/jpeg','jpg',:original,:compressed,:thumb,8,11,:hash,'now')");
        foreach ([1,2] as $i) {
            $token = str_repeat((string) $i,32); $prefix = 'storage/media/1/' . $token;
            file_put_contents($sourceDir . DIRECTORY_SEPARATOR . $token . '-original.jpg','original');
            file_put_contents($sourceDir . DIRECTORY_SEPARATOR . $token . '-compressed.jpg',$i===1 ? 'compressed1' : 'incorrect22');
            file_put_contents($sourceDir . DIRECTORY_SEPARATOR . $token . '-thumb.jpg','thumb');
            $insert->execute([':message'=>$i===1 ? $message : null, ':original'=>$prefix.'-original.jpg', ':compressed'=>$prefix.'-compressed.jpg', ':thumb'=>$prefix.'-thumb.jpg', ':hash'=>hash('sha256','compressed'.$i)]);
        }
        $pdo->exec("INSERT INTO message_media (owner_user_id,message_id,media_id,created_at) VALUES (1,$message,1,'first'),(1,$message,2,'second')");
        $default = new SharedHistoryBackfill($pdo);
        $suite->throws(static fn () => $default->copy($identity,'phase5-session-integrated-mms')); // default remains fail closed
        $backfill = new SharedHistoryBackfill($pdo, new SharedMediaStager($source,$stage));
        $suite->throws(static fn () => $backfill->copy($identity,'phase5-session-integrated-mms'));
        foreach (['shared_conversations','shared_messages','shared_notification_archive','shared_media_archive','shared_media_archive_links'] as $table) $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn());
        $suite->same(true, is_file($stage . DIRECTORY_SEPARATOR . '1' . DIRECTORY_SEPARATOR . 'manifest.json'));
        $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM smtp_notifications')->fetchColumn());
        file_put_contents($sourceDir . DIRECTORY_SEPARATOR . str_repeat('2',32) . '-compressed.jpg','compressed2');
        $suite->same(['conversation_id'=>1,'messages'=>1,'existing'=>false], $backfill->copy($identity,'phase5-session-integrated-mms'));
        $suite->same(['conversation_id'=>1,'messages'=>1,'existing'=>true], $backfill->copy($identity,'phase5-session-integrated-mms'));
        $suite->same(2, (int) $pdo->query('SELECT COUNT(*) FROM shared_media_archive')->fetchColumn());
        $suite->same(3, (int) $pdo->query('SELECT COUNT(*) FROM shared_media_archive_links')->fetchColumn());
        $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM shared_notification_archive')->fetchColumn());
        $pdo->exec("DELETE FROM message_media WHERE owner_user_id=1 AND message_id=$message AND media_id=2");
        $suite->throws(static fn () => $backfill->copy($identity,'phase5-session-integrated-mms'));
        $suite->same(3, (int) $pdo->query('SELECT COUNT(*) FROM shared_media_archive_links')->fetchColumn());
        $suite->same('body', $pdo->query('SELECT text FROM messages WHERE id=' . $message)->fetchColumn());
        $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
    } finally { $remove($root); }
});

$suite->run('shared media archive upgrade creates empty tables without changing history', function () use ($suite): void {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys=ON');
    $pdo->exec('CREATE TABLE schema_migrations (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
    $files = glob(dirname(__DIR__) . '/database/migrations/*.sql') ?: []; sort($files, SORT_STRING);
    foreach (array_slice($files,0,20) as $file) {
        $pdo->exec((string) file_get_contents($file));
        $pdo->prepare("INSERT INTO schema_migrations (version,applied_at) VALUES (:version,'now')")->execute([':version'=>basename($file)]);
    }
    $pdo->exec("INSERT INTO provider_identities (ns_user,ns_domain,created_at) VALUES ('alice','example.invalid','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES ('15557654321','example.invalid','alice','',1,'now','now');
        INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,created_at,updated_at) VALUES (1,1,'kept','example.invalid','now','now');
        INSERT INTO shared_messages (conversation_id,ns_message_id,direction,text,occurred_at,created_at,updated_at) VALUES (1,'kept-message','inbound','kept text','now','now','now')");
    $before = $pdo->query('SELECT * FROM shared_messages')->fetch(PDO::FETCH_ASSOC);
    (new Migrator())->migrate($pdo, dirname(__DIR__) . '/database/migrations');
    $suite->same($before, $pdo->query('SELECT * FROM shared_messages')->fetch(PDO::FETCH_ASSOC));
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shared_media_archive')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shared_media_archive_links')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('dormant media archive coordinates staged files and message links with rollback', function () use ($suite): void {
    $pdo = phase4Database();
    $message = insertPhase5InboundMessage($pdo, 1, 'archive-media-message', 'body', '15550002222', '15557654321');
    $other = insertPhase5InboundMessage($pdo, 1, 'archive-media-other', 'other', '15550002222', '15557654321');
    $identity = (int) $pdo->query("SELECT id FROM provider_identities WHERE ns_user='alice'")->fetchColumn();
    $pdo->exec("INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,legacy_session_row_id,ns_domain,created_at,updated_at)
        SELECT $identity,1,session_id,id,ns_domain,'now','now' FROM sessions_cache ORDER BY id;
        INSERT INTO shared_messages (conversation_id,legacy_message_id,ns_message_id,direction,occurred_at,created_at,updated_at)
        SELECT s.id,m.id,m.ns_message_id,m.direction,m.occurred_at,'now','now' FROM messages m JOIN shared_conversations s ON s.legacy_session_row_id=(SELECT id FROM sessions_cache WHERE owner_user_id=m.owner_user_id AND session_id=m.session_id)");
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sms-archive-test-' . bin2hex(random_bytes(8));
    $source = $root . DIRECTORY_SEPARATOR . 'source'; $stage = $root . DIRECTORY_SEPARATOR . 'stage';
    $sourceDir = $source . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . '1';
    if (!mkdir($sourceDir,0700,true) || !mkdir($stage,0700,true)) throw new RuntimeException('Could not create archive fixture.');
    $remove = static function (string $path) use (&$remove): void {
        if (is_dir($path) && !is_link($path)) { foreach (scandir($path) ?: [] as $entry) if ($entry!=='.' && $entry!=='..') $remove($path . DIRECTORY_SEPARATOR . $entry); @rmdir($path); } else @unlink($path);
    };
    $token = str_repeat('d',32); $prefix = 'storage/media/1/' . $token;
    try {
        file_put_contents($sourceDir . DIRECTORY_SEPARATOR . $token . '-original.jpg','original');
        file_put_contents($sourceDir . DIRECTORY_SEPARATOR . $token . '-compressed.jpg','compressed');
        file_put_contents($sourceDir . DIRECTORY_SEPARATOR . $token . '-thumb.jpg','thumb');
        $insert = $pdo->prepare("INSERT INTO media (owner_user_id,message_id,original_name,mime_type,extension,original_path,compressed_path,thumbnail_path,original_size,compressed_size,sha256,created_at) VALUES (1,:message,'test.jpg','image/jpeg','jpg',:original,:compressed,:thumb,8,10,:hash,'now')");
        $insert->execute([':message'=>$message, ':original'=>$prefix.'-original.jpg', ':compressed'=>$prefix.'-compressed.jpg', ':thumb'=>$prefix.'-thumb.jpg', ':hash'=>hash('sha256','compressed')]);
        $pdo->exec("INSERT INTO message_media (owner_user_id,message_id,media_id,created_at) VALUES (1,$message,1,'linked-time')");
        $archive = new SharedMediaArchive($pdo, new SharedMediaStager($source,$stage));
        $suite->throws(static fn () => $archive->archive($message,1,2));
        $suite->same(false, is_dir($stage . DIRECTORY_SEPARATOR . '1')); // mismatched message rejected before copying
        $pdo->exec("CREATE TRIGGER test_archive_abort BEFORE INSERT ON shared_media_archive_links BEGIN SELECT RAISE(ABORT,'test'); END");
        $suite->throws(static fn () => $archive->archive($message,1,1));
        $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shared_media_archive')->fetchColumn());
        $suite->same(true, is_file($stage . DIRECTORY_SEPARATOR . '1' . DIRECTORY_SEPARATOR . 'manifest.json'));
        $pdo->exec('DROP TRIGGER test_archive_abort');
        $suite->same(['media_id'=>1,'links'=>2,'existing'=>false], $archive->archive($message,1,1));
        $suite->same(['media_id'=>1,'links'=>2,'existing'=>true], $archive->archive($message,1,1));
        $suite->same(2, (int) $pdo->query('SELECT COUNT(*) FROM shared_media_archive_links')->fetchColumn());
        $suite->same('linked-time', $pdo->query("SELECT linked_at FROM shared_media_archive_links WHERE link_kind='linked'")->fetchColumn());
        $suite->throws(static fn () => $archive->archive($other,1,2)); // attachment not linked to other message
        $pdo->exec("UPDATE media SET original_name='changed.jpg' WHERE id=1");
        $suite->throws(static fn () => $archive->archive($message,1,1));
        $suite->same('test.jpg', $pdo->query('SELECT original_name FROM shared_media_archive')->fetchColumn());
        $suite->same('compressed', file_get_contents($sourceDir . DIRECTORY_SEPARATOR . $token . '-compressed.jpg'));
        $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
    } finally { $remove($root); }
});

$suite->run('private media staging verifies copies and safely resumes an interrupted fixture', function () use ($suite): void {
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sms-stage-test-' . bin2hex(random_bytes(8));
    $source = $root . DIRECTORY_SEPARATOR . 'source'; $stage = $root . DIRECTORY_SEPARATOR . 'stage';
    $sourceDir = $source . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . '1';
    if (!mkdir($sourceDir, 0700, true) || !mkdir($stage, 0700, true)) throw new RuntimeException('Could not create staging fixture.');
    $remove = static function (string $path) use (&$remove): void {
        if (is_dir($path) && !is_link($path)) { foreach (scandir($path) ?: [] as $entry) if ($entry !== '.' && $entry !== '..') $remove($path . DIRECTORY_SEPARATOR . $entry); @rmdir($path); } else @unlink($path);
    };
    $token = str_repeat('b',32); $prefix = 'storage/media/1/' . $token;
    try {
        file_put_contents($sourceDir . DIRECTORY_SEPARATOR . $token . '-original.jpg', 'original');
        file_put_contents($sourceDir . DIRECTORY_SEPARATOR . $token . '-compressed.jpg', 'compressed');
        file_put_contents($sourceDir . DIRECTORY_SEPARATOR . $token . '-thumb.jpg', 'thumb');
        $media = ['id'=>7,'owner_user_id'=>1,'original_path'=>$prefix . '-original.jpg', 'compressed_path'=>$prefix . '-compressed.jpg',
            'thumbnail_path'=>$prefix . '-thumb.jpg','original_size'=>8,'compressed_size'=>10,'sha256'=>hash('sha256','compressed')];
        $stager = new SharedMediaStager($source, $stage);
        $suite->same(['media_id'=>7,'files'=>3], $stager->stage($media));
        $dir = $stage . DIRECTORY_SEPARATOR . '7';
        $suite->same('compressed', file_get_contents($dir . DIRECTORY_SEPARATOR . 'compressed.jpg'));
        $manifest = json_decode((string) file_get_contents($dir . DIRECTORY_SEPARATOR . 'manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $suite->same(hash('sha256','compressed'), $manifest['files']['compressed']['sha256']);
        $suite->same(['media_id'=>7,'files'=>3], $stager->stage($media));
        // Simulate a crash after publishing only part of the bundle.
        unlink($dir . DIRECTORY_SEPARATOR . 'thumb.jpg'); unlink($dir . DIRECTORY_SEPARATOR . 'manifest.json');
        file_put_contents($dir . DIRECTORY_SEPARATOR . '.part-' . str_repeat('c',32), 'interrupted');
        $suite->same(['media_id'=>7,'files'=>3], $stager->stage($media));
        $suite->same('thumb', file_get_contents($dir . DIRECTORY_SEPARATOR . 'thumb.jpg'));
        $suite->same('interrupted', file_get_contents($dir . DIRECTORY_SEPARATOR . '.part-' . str_repeat('c',32))); // not deleted blindly
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'compressed.jpg', 'mismatched');
        $suite->throws(static fn () => $stager->stage($media));
        $suite->same('mismatched', file_get_contents($dir . DIRECTORY_SEPARATOR . 'compressed.jpg'));
        $bad = $media; $bad['id']=8; $bad['original_path']='storage/media/2/../../secret';
        $suite->throws(static fn () => $stager->stage($bad));
        $bad = $media; $bad['id']=9; $bad['sha256']=str_repeat('0',64);
        $suite->throws(static fn () => $stager->stage($bad));
        $suite->same('compressed', file_get_contents($sourceDir . DIRECTORY_SEPARATOR . $token . '-compressed.jpg'));
    } finally { $remove($root); }
});

$suite->run('shared media preflight checks referenced files without exposing or modifying them', function () use ($suite): void {
    $pdo = phase4Database();
    $message = insertPhase5InboundMessage($pdo, 1, 'media-audit', 'private', '15550002222', '15557654321');
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sms-media-audit-' . bin2hex(random_bytes(8));
    $dir = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . '1';
    if (!mkdir($dir, 0700, true)) throw new RuntimeException('Could not create test directory.');
    $token = str_repeat('a', 32);
    $orig = $dir . DIRECTORY_SEPARATOR . $token . '-original.jpg';
    $compressed = $dir . DIRECTORY_SEPARATOR . $token . '-compressed.jpg';
    $thumb = $dir . DIRECTORY_SEPARATOR . $token . '-thumb.jpg';
    try {
        file_put_contents($orig, 'original'); file_put_contents($compressed, 'compressed'); file_put_contents($thumb, 'thumb');
        $insert = $pdo->prepare("INSERT INTO media (owner_user_id,message_id,original_name,mime_type,extension,original_path,compressed_path,thumbnail_path,original_size,compressed_size,sha256,created_at) VALUES (1,:message,'private.jpg','image/jpeg','jpg',:original,:compressed,:thumb,8,10,:hash,'now')");
        $insert->execute([':message'=>$message, ':original'=>'storage/media/1/' . $token . '-original.jpg', ':compressed'=>'storage/media/1/' . $token . '-compressed.jpg', ':thumb'=>'storage/media/1/' . $token . '-thumb.jpg', ':hash'=>hash('sha256', 'compressed')]);
        $check = new SharedMediaReadiness($pdo, $root);
        $pdo->exec('PRAGMA query_only=ON'); $pdo->beginTransaction();
        $result = $check->inspect();
        $suite->same(1, $result['referenced_media']);
        $suite->same(0, $result['missing_or_unreadable_files']);
        $suite->same(0, $result['compressed_hash_mismatches']);
        $suite->same($result, $check->inspect());
        $pdo->commit(); $pdo->exec('PRAGMA query_only=OFF');
        file_put_contents($compressed, 'mismatched'); // same size, different digest
        $suite->same(1, $check->inspect()['compressed_hash_mismatches']);
        unlink($thumb);
        $suite->same(1, $check->inspect()['missing_or_unreadable_files']);
        $pdo->exec("UPDATE media SET original_path='storage/media/2/../../secret',sha256='bad' WHERE id=1");
        $result = $check->inspect();
        $suite->same(1, $result['invalid_paths']);
        $suite->same(1, $result['invalid_hash_metadata']);
        $suite->true(!str_contains((string) json_encode($result), 'private'));
        $suite->same('mismatched', file_get_contents($compressed));
        $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES ('media-audit-other','media-audit-other@example.invalid','hash','user','active','now','now');
            INSERT INTO media (owner_user_id,message_id,original_name,mime_type,extension,original_path,original_size,sha256,created_at) VALUES (2,$message,'other.jpg','image/jpeg','jpg','bad',1,'bad','now');
            INSERT INTO media (owner_user_id,message_id,original_name,mime_type,extension,original_path,original_size,sha256,created_at) VALUES (1,NULL,'unlinked.jpg','image/jpeg','jpg','bad',1,'bad','now')");
        $suite->same(1, $check->inspect()['direct_owner_mismatches']);
        $suite->same(2, $check->inspect()['referenced_media']);
        $suite->same(1, $check->inspect()['unlinked_media']);
        $suite->same(3, (int) $pdo->query('SELECT COUNT(*) FROM media')->fetchColumn());
    } finally {
        @unlink($orig); @unlink($compressed); @unlink($thumb);
        @rmdir($dir); @rmdir(dirname($dir)); @rmdir(dirname(dirname($dir))); @rmdir($root);
    }
});

$suite->run('notification archive migration upgrades without changing live queue', function () use ($suite): void {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys=ON');
    $pdo->exec('CREATE TABLE schema_migrations (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
    $files = glob(dirname(__DIR__) . '/database/migrations/*.sql') ?: []; sort($files, SORT_STRING);
    foreach (array_slice($files,0,18) as $file) {
        $pdo->exec((string) file_get_contents($file));
        $pdo->prepare("INSERT INTO schema_migrations (version,applied_at) VALUES (:version,'now')")->execute([':version'=>basename($file)]);
    }
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES ('archive-upgrade','archive-upgrade@example.invalid','hash','user','active','now','now');
        INSERT INTO sessions_cache (owner_user_id,ns_domain,session_id,created_at,updated_at) VALUES (1,'example.invalid','archive-session','now','now');
        INSERT INTO messages (owner_user_id,session_id,ns_message_id,direction,occurred_at,created_at,updated_at) VALUES (1,'archive-session','archive-message','inbound','now','now','now');
        INSERT INTO smtp_notifications (owner_user_id,message_id,status,next_attempt_at,created_at,updated_at) VALUES (1,1,'sent','now','now','now')");
    $queue = $pdo->query('SELECT * FROM smtp_notifications')->fetch(PDO::FETCH_ASSOC);
    (new Migrator())->migrate($pdo, dirname(__DIR__) . '/database/migrations');
    $suite->same($queue, $pdo->query('SELECT * FROM smtp_notifications')->fetch(PDO::FETCH_ASSOC));
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shared_notification_archive')->fetchColumn());
    $suite->same(23, (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('dormant backfill archives notification snapshots without changing the live queue', function () use ($suite): void {
    $pdo = phase4Database();
    $message = insertPhase5InboundMessage($pdo, 1, 'archive-inbound', 'private', '15550002222', '15557654321');
    $pdo->exec("INSERT INTO smtp_notifications (owner_user_id,message_id,status,attempts,retry_count,next_attempt_at,claimed_at,claim_token,sent_at,created_at,updated_at)
        VALUES (1,$message,'claimed',2,1,'next','claim','private-token',NULL,'created','updated')");
    $before = $pdo->query('SELECT * FROM smtp_notifications')->fetch(PDO::FETCH_ASSOC);
    $identity = (int) $pdo->query("SELECT id FROM provider_identities WHERE ns_user='alice'")->fetchColumn();
    $backfill = new SharedHistoryBackfill($pdo);
    $backfill->copy($identity, 'phase5-session-archive-inbound');
    $backfill->copy($identity, 'phase5-session-archive-inbound');
    $suite->same($before, $pdo->query('SELECT * FROM smtp_notifications')->fetch(PDO::FETCH_ASSOC));
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM shared_notification_archive')->fetchColumn());
    $archive = $pdo->query('SELECT * FROM shared_notification_archive')->fetch(PDO::FETCH_ASSOC);
    foreach (['status','attempts','retry_count','next_attempt_at','claimed_at','claim_token','sent_at','last_error_code','created_at','updated_at'] as $field) $suite->same($before[$field], $archive[$field]);
    $suite->same(1, (int) $archive['recipient_user_id']);
    $suite->same('archive-inbound', $pdo->query('SELECT m.ns_message_id FROM shared_notification_archive n JOIN shared_messages m ON m.id=n.shared_message_id')->fetchColumn());
    $pdo->exec("UPDATE smtp_notifications SET status='sent', sent_at='later' WHERE message_id=$message");
    $suite->throws(static fn () => $backfill->copy($identity, 'phase5-session-archive-inbound'));
    $suite->same('claimed', $pdo->query('SELECT status FROM shared_notification_archive')->fetchColumn());
    $pdo->exec('DELETE FROM smtp_notifications');
    $suite->throws(static fn () => $backfill->copy($identity, 'phase5-session-archive-inbound'));
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('dormant shared history backfill refuses dependencies and rolls back conflicts', function () use ($suite): void {
    $pdo = phase4Database();
    $messageId = insertPhase5InboundMessage($pdo, 1, 'blocked-message', 'body', '15550002222', '15557654321');
    $identity = (int) $pdo->query("SELECT id FROM provider_identities WHERE ns_user='alice'")->fetchColumn();
    $backfill = new SharedHistoryBackfill($pdo);
    $pdo->exec("INSERT INTO media (owner_user_id,message_id,original_name,mime_type,extension,original_path,original_size,sha256,created_at) VALUES (1,$messageId,'x.jpg','image/jpeg','jpg','missing',1,'hash','now')");
    $suite->throws(static fn () => $backfill->copy($identity, 'phase5-session-blocked-message'));
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shared_conversations')->fetchColumn());
    $pdo->exec("DELETE FROM media; INSERT INTO smtp_notifications (owner_user_id,message_id,next_attempt_at,created_at,updated_at) VALUES (1,$messageId,'now','now','now')");
    $pdo->exec("DELETE FROM smtp_notifications; INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES ('job-other','job-other@example.invalid','hash','user','active','now','now');
        INSERT INTO scheduled_messages (owner_user_id,sms_number,recipient_number,body,scheduled_at,timezone,status,created_at,updated_at) VALUES (2,'15557654321','15550002222','reply','now','UTC','queued','now','now');
        INSERT INTO auto_reply_events (owner_user_id,message_id,sms_number,remote_number,event_kind,scheduled_message_id,status,created_at,updated_at) VALUES (1,$messageId,'15557654321','15550002222','auto_reply',1,'queued','now','now')");
    $suite->throws(static fn () => $backfill->copy($identity, 'phase5-session-blocked-message'));
    $pdo->exec("DELETE FROM auto_reply_events; DELETE FROM scheduled_messages; INSERT INTO shared_conversations (identity_id,sms_number_id,provider_session_id,ns_domain,created_at,updated_at) VALUES ($identity,1,'other','example.invalid','now','now');
        INSERT INTO shared_messages (conversation_id,ns_message_id,direction,occurred_at,created_at,updated_at) VALUES (1,'blocked-message','inbound','now','now','now')");
    $suite->throws(static fn () => $backfill->copy($identity, 'phase5-session-blocked-message'));
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM shared_conversations')->fetchColumn());
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM shared_messages')->fetchColumn());
    $suite->same('body', $pdo->query('SELECT text FROM messages')->fetchColumn());
    $pdo->beginTransaction(); $suite->throws(static fn () => $backfill->copy($identity, 'phase5-session-blocked-message')); $suite->true($pdo->inTransaction()); $pdo->rollBack();
    $pdo->exec('PRAGMA foreign_keys=OFF'); $suite->throws(static fn () => $backfill->copy($identity, 'phase5-session-blocked-message')); $pdo->exec('PRAGMA foreign_keys=ON');
    $pdo->exec("INSERT INTO schema_migrations (version,applied_at) VALUES ('024_unknown.sql','now')");
    $suite->throws(static fn () => $backfill->copy($identity, 'phase5-session-blocked-message'));
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM shared_conversations')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('canonical history resolver anchors existing history without authorizing or changing it', function () use ($suite): void {
    $pdo = phase4Database();
    $identity = (int) $pdo->query("SELECT id FROM provider_identities WHERE ns_user = 'alice'")->fetchColumn();
    insertPhase5InboundMessage($pdo, 1, 'canonical-test', 'private body', '15550002222', '+1 (555) 765-4321');
    $service = new CanonicalHistoryResolver($pdo);
    $suite->same(['status' => 'resolved', 'owner_user_id' => 1, 'sms_number_id' => 1], $service->resolve($identity, 'phase5-session-canonical-test'));
    $suite->same(['status' => 'not_found'], $service->resolve($identity, 'absent'));
    $suite->same(['status' => 'not_found'], $service->resolve($identity + 100, 'phase5-session-canonical-test'));
    $suite->same(['status' => 'invalid'], $service->resolve(0, 'x'));
    $pdo->exec("UPDATE sessions_cache SET smsani = '' WHERE session_id = 'phase5-session-canonical-test'");
    $suite->same(['status' => 'invalid_number'], $service->resolve($identity, 'phase5-session-canonical-test'));
    $pdo->exec("UPDATE sessions_cache SET smsani = '15550003333' WHERE session_id = 'phase5-session-canonical-test'");
    $suite->same(['status' => 'number_not_found'], $service->resolve($identity, 'phase5-session-canonical-test'));
    $pdo->exec("UPDATE sessions_cache SET smsani = '15557654321' WHERE session_id = 'phase5-session-canonical-test'");
    $pdo->exec("INSERT INTO sms_numbers (ns_number, ns_domain, owner_ns_user, label, active, created_at, updated_at) VALUES ('5557654321', 'example.invalid', 'alice', '', 1, 'now', 'now')");
    $suite->same(['status' => 'ambiguous_number'], $service->resolve($identity, 'phase5-session-canonical-test'));
    $pdo->exec("DELETE FROM sms_numbers WHERE ns_number = '5557654321'");
    $pdo->exec('DELETE FROM provider_identity_memberships WHERE user_id = 1');
    $suite->same(['status' => 'missing_membership'], $service->resolve($identity, 'phase5-session-canonical-test'));
    $suite->same(1, (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE ns_message_id = 'canonical-test'")->fetchColumn());
});

$suite->run('owner-independent history copy prototype preserves fixture state and rejects drift', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec((string) file_get_contents(dirname(__DIR__) . '/tests/Fixtures/canonical_history_prototype.sql'));
    (new Seeder())->seedFirstUser($pdo, 1);
    insertPhase5InboundMessage($pdo, 1, 'prototype-message', 'preserve private text', '15550002222', '15557654321');
    $pdo->exec("UPDATE sessions_cache SET local_read_status='unread', local_deleted_at='then', remote_deleted_at='earlier' WHERE session_id='phase5-session-prototype-message';
        UPDATE messages SET deleted_at='then' WHERE ns_message_id='prototype-message';
        INSERT INTO session_folder (owner_user_id,session_id,folder_id,updated_at) SELECT 1,'phase5-session-prototype-message',id,'now' FROM folders WHERE owner_user_id=1 AND folder_key='spam'");
    $copy = new CanonicalHistoryPrototype($pdo);
    $copy->copy();
    $copy->copy();
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM prototype_messages')->fetchColumn());
    $conversation = $pdo->query('SELECT * FROM prototype_conversations')->fetch(PDO::FETCH_ASSOC);
    $session = json_decode((string) $conversation['session_snapshot'], true, 512, JSON_THROW_ON_ERROR);
    $folder = json_decode((string) $conversation['folder_snapshot'], true, 512, JSON_THROW_ON_ERROR);
    $message = json_decode((string) $pdo->query('SELECT message_snapshot FROM prototype_messages')->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
    $suite->same('unread', $session['local_read_status']);
    $suite->same('then', $session['local_deleted_at']);
    $suite->same('earlier', $session['remote_deleted_at']);
    $suite->same('spam', $folder['folder_key']);
    $suite->same('preserve private text', $message['text']);
    $suite->same('then', $message['deleted_at']);
    $suite->true(!array_key_exists('owner_user_id', $session) && !array_key_exists('owner_user_id', $message));
    $pdo->exec("UPDATE messages SET text='changed' WHERE ns_message_id='prototype-message'");
    $suite->throws(static fn () => $copy->copy());
    $suite->same('preserve private text', json_decode((string) $pdo->query('SELECT message_snapshot FROM prototype_messages')->fetchColumn(), true)['text']);
    $pdo->exec('DELETE FROM users WHERE id=1');
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM prototype_conversations')->fetchColumn());
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM prototype_messages')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('owner-independent fixture copies direct and linked media metadata without copying files', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec((string) file_get_contents(dirname(__DIR__) . '/tests/Fixtures/canonical_history_prototype.sql'));
    $first = insertPhase5InboundMessage($pdo, 1, 'prototype-media-first', 'first', '15550002222', '15557654321');
    $second = insertPhase5InboundMessage($pdo, 1, 'prototype-media-second', 'second', '15550002222', '15557654321');
    $pdo->exec("INSERT INTO media (owner_user_id,message_id,original_name,mime_type,extension,original_path,original_size,sha256,created_at) VALUES (1,$first,'file.jpg','image/jpeg','jpg','private/not-copied',1,'hash','now');
        INSERT INTO message_media (owner_user_id,message_id,media_id,created_at) VALUES (1,$first,1,'first-link'),(1,$second,1,'second-link')");
    $copy = new CanonicalHistoryPrototype($pdo);
    $copy->copy(); $copy->copy();
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM prototype_media')->fetchColumn());
    $suite->same(3, (int) $pdo->query('SELECT COUNT(*) FROM prototype_media_links')->fetchColumn());
    $suite->same(1, (int) $pdo->query("SELECT COUNT(*) FROM prototype_media_links WHERE link_kind='direct'")->fetchColumn());
    $suite->same(2, (int) $pdo->query("SELECT COUNT(*) FROM prototype_media_links WHERE link_kind='linked'")->fetchColumn());
    $metadata = json_decode((string) $pdo->query('SELECT media_snapshot FROM prototype_media')->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
    $suite->same('file.jpg', $metadata['original_name']);
    $suite->true(!array_key_exists('owner_user_id', $metadata));
    $pdo->exec("UPDATE media SET original_name='changed.jpg' WHERE id=1");
    $suite->throws(static fn () => $copy->copy());
    $suite->same('file.jpg', json_decode((string) $pdo->query('SELECT media_snapshot FROM prototype_media')->fetchColumn(), true)['original_name']);
    $pdo->exec('DELETE FROM users WHERE id=1');
    $suite->same(3, (int) $pdo->query('SELECT COUNT(*) FROM prototype_media_links')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('owner-independent prototype preserves notification state without queueing or resending', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec((string) file_get_contents(dirname(__DIR__) . '/tests/Fixtures/canonical_history_prototype.sql'));
    $first = insertPhase5InboundMessage($pdo, 1, 'notice-queued', 'body', '15550002222', '15557654321');
    $second = insertPhase5InboundMessage($pdo, 1, 'notice-sent', 'body', '15550002222', '15557654321');
    $pdo->exec("INSERT INTO smtp_notifications (owner_user_id,message_id,status,attempts,retry_count,next_attempt_at,claimed_at,claim_token,sent_at,created_at,updated_at) VALUES
        (1,$first,'claimed',2,1,'2026-01-02T00:00:00Z','2026-01-01T00:00:00Z','token',NULL,'now','now'),
        (1,$second,'sent',1,0,'2026-01-02T00:00:00Z',NULL,NULL,'2026-01-03T00:00:00Z','now','now')");
    $copy = new CanonicalHistoryPrototype($pdo);
    $copy->copy(); $copy->copy();
    $suite->same(2, (int) $pdo->query('SELECT COUNT(*) FROM smtp_notifications')->fetchColumn());
    $suite->same(2, (int) $pdo->query('SELECT COUNT(*) FROM prototype_notifications')->fetchColumn());
    $records = $pdo->query('SELECT n.recipient_user_id,n.notification_snapshot,m.provider_message_id FROM prototype_notifications n JOIN prototype_messages m ON m.id=n.message_id ORDER BY n.legacy_notification_id')->fetchAll(PDO::FETCH_ASSOC);
    $claimed = json_decode((string) $records[0]['notification_snapshot'], true, 512, JSON_THROW_ON_ERROR);
    $sent = json_decode((string) $records[1]['notification_snapshot'], true, 512, JSON_THROW_ON_ERROR);
    $suite->same(1, (int) $records[0]['recipient_user_id']);
    $suite->same('notice-queued', $records[0]['provider_message_id']);
    $suite->same('claimed', $claimed['status']);
    $suite->same(2, (int) $claimed['attempts']);
    $suite->same('token', $claimed['claim_token']);
    $suite->same('sent', $sent['status']);
    $suite->same('2026-01-03T00:00:00Z', $sent['sent_at']);
    $pdo->exec("UPDATE smtp_notifications SET status='failed' WHERE message_id=$first");
    $suite->throws(static fn () => $copy->copy());
    $suite->same('claimed', json_decode((string) $pdo->query('SELECT notification_snapshot FROM prototype_notifications ORDER BY id LIMIT 1')->fetchColumn(), true)['status']);
});

$suite->run('owner-independent copy prototype rejects scheduled jobs and rolls back fixture copies', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec((string) file_get_contents(dirname(__DIR__) . '/tests/Fixtures/canonical_history_prototype.sql'));
    insertPhase5InboundMessage($pdo, 1, 'prototype-clean', 'clean', '15550002222', '15557654321');
    insertPhase5InboundMessage($pdo, 1, 'prototype-job', 'job', '15550002222', '15557654321');
    $pdo->exec("INSERT INTO scheduled_messages (owner_user_id,sms_number,recipient_number,body,scheduled_at,timezone,status,session_id,created_at,updated_at) VALUES (1,'15557654321','15550002222','reply','now','UTC','queued','phase5-session-prototype-job','now','now')");
    $copy = new CanonicalHistoryPrototype($pdo);
    $suite->throws(static fn () => $copy->copy());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM prototype_conversations')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM prototype_messages')->fetchColumn());
    $suite->same(2, (int) $pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn());
    $suite->same(false, $pdo->inTransaction());
});

$suite->run('canonical candidate staging is atomic idempotent and leaves legacy history untouched', function () use ($suite): void {
    $pdo = phase4Database();
    (new Seeder())->seedFirstUser($pdo, 1);
    insertPhase5InboundMessage($pdo, 1, 'candidate-first', 'first body', '15550002222', '15557654321');
    insertPhase5InboundMessage($pdo, 1, 'candidate-second', 'second body', '15550002222', '15557654321');
    $pdo->exec("UPDATE sessions_cache SET local_read_status='unread' WHERE session_id='phase5-session-candidate-first';
        INSERT INTO session_folder (owner_user_id,session_id,folder_id,updated_at) SELECT 1,'phase5-session-candidate-first',id,'now' FROM folders WHERE owner_user_id=1 AND folder_key='spam'");
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM canonical_history_candidates')->fetchColumn());
    $backfill = new CanonicalHistoryCandidateBackfill($pdo);
    $suite->same(['inserted'=>2,'existing'=>0], $backfill->stage());
    $suite->same(['inserted'=>0,'existing'=>2], $backfill->stage());
    $suite->same('first body', $pdo->query("SELECT text FROM messages WHERE ns_message_id='candidate-first'")->fetchColumn());
    $suite->same('unread', $pdo->query("SELECT local_read_status FROM sessions_cache WHERE session_id='phase5-session-candidate-first'")->fetchColumn());
    $suite->same('spam', $pdo->query("SELECT f.folder_key FROM session_folder sf JOIN folders f ON f.id=sf.folder_id")->fetchColumn());
    $pdo->exec("DELETE FROM canonical_history_candidates WHERE session_id='phase5-session-candidate-first'; UPDATE sessions_cache SET smsani='' WHERE session_id='phase5-session-candidate-second'");
    $suite->throws(static fn () => $backfill->stage());
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM canonical_history_candidates')->fetchColumn());
    $pdo->exec("UPDATE sessions_cache SET smsani='15557654321' WHERE session_id='phase5-session-candidate-second';
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES ('15550003333','example.invalid','alice','',1,'now','now');
        UPDATE canonical_history_candidates SET sms_number_id=2 WHERE session_id='phase5-session-candidate-second'");
    $suite->throws(static fn () => $backfill->stage()); // rolls back even after staging the first row
    $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM canonical_history_candidates')->fetchColumn());
    $pdo->beginTransaction();
    $suite->throws(static fn () => $backfill->stage());
    $suite->true($pdo->inTransaction());
    $pdo->rollBack();
    $pdo->exec('PRAGMA foreign_keys=OFF');
    $suite->throws(static fn () => $backfill->stage());
    $pdo->exec('PRAGMA foreign_keys=ON');
    $pdo->exec("DELETE FROM sessions_cache WHERE session_id='phase5-session-candidate-second'");
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM canonical_history_candidates')->fetchColumn());
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('canonical history dry run preserves state and inventories linked records without copying data', function () use ($suite): void {
    $pdo = phase4Database();
    (new Seeder())->seedFirstUser($pdo, 1);
    $identity = (int) $pdo->query("SELECT id FROM provider_identities WHERE ns_user='alice'")->fetchColumn();
    $message = insertPhase5InboundMessage($pdo, 1, 'plan-message', 'private content', '15550002222', '15557654321');
    insertPhase5InboundMessage($pdo, 1, 'plan-other', 'other private content', '15550002222', '15557654321');
    $pdo->exec("UPDATE sessions_cache SET local_read_status='unread', local_deleted_at='now', last_status='read' WHERE session_id='phase5-session-plan-message';
        INSERT INTO session_folder (owner_user_id,session_id,folder_id,updated_at) SELECT 1,'phase5-session-plan-message',id,'now' FROM folders WHERE owner_user_id=1 AND folder_key='spam';
        INSERT INTO media (owner_user_id,message_id,original_name,mime_type,extension,original_path,original_size,sha256,created_at)
        VALUES (1,$message,'private.jpg','image/jpeg','jpg','private-path',1,'hash','now');
        INSERT INTO message_media (owner_user_id,message_id,media_id,created_at) VALUES (1,$message,1,'now');
        INSERT INTO messages (owner_user_id,session_id,ns_message_id,direction,occurred_at,deleted_at,created_at,updated_at)
        VALUES (1,'phase5-session-plan-message','plan-deleted','inbound','now','now','now','now');");
    $planner = new CanonicalHistoryPlan($pdo);
    $pdo->exec('PRAGMA query_only=ON');
    $plan = $planner->inspect($identity, 'phase5-session-plan-message');
    $suite->same(1, $plan['legacy_owner_id']);
    $suite->same(1, $plan['sms_number_id']);
    $suite->same('unread', $plan['local_read_status']);
    $suite->same('read', $plan['provider_read_status']);
    $suite->same(true, $plan['locally_deleted']);
    $suite->same('spam', $plan['folder_key']);
    $suite->same(2, $plan['counts']['messages']);
    $suite->same(1, $plan['counts']['deleted_messages']);
    $suite->same(1, $plan['counts']['direct_media_links']);
    $suite->same(1, $plan['counts']['message_media_links']);
    $suite->true(!str_contains((string) json_encode($plan), 'private'));
    $suite->same(false, $pdo->inTransaction());
    $pdo->beginTransaction();
    $suite->same($plan, $planner->inspect($identity, 'phase5-session-plan-message'));
    $suite->throws(static fn () => $planner->inspect($identity, 'does-not-exist'));
    $suite->true($pdo->inTransaction());
    $pdo->rollBack();
    $suite->throws(static fn () => $planner->inspect($identity, 'does-not-exist'));
    $suite->same(false, $pdo->inTransaction());
    $suite->same(3, (int) $pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn());
});

$suite->run('canonical history inventory counts legacy state and unresolved rows without changes', function () use ($suite): void {
    $pdo = phase4Database();
    insertPhase5InboundMessage($pdo, 1, 'inventory-good', 'private', '15550002222', '15557654321');
    insertPhase5InboundMessage($pdo, 1, 'inventory-missing', 'private', '15550002222', '');
    insertPhase5InboundMessage($pdo, 1, 'inventory-domain', 'private', '15550002222', '15557654321', 'wrong.invalid');
    $pdo->exec("UPDATE sessions_cache SET local_read_status='unread', local_deleted_at='now' WHERE session_id='phase5-session-inventory-good'");
    $pdo->exec('PRAGMA query_only = ON');
    $pdo->beginTransaction();
    $inventory = new CanonicalHistoryInventory($pdo);
    $result = $inventory->inspect();
    $suite->same(3, $result['session_rows']);
    $suite->same(1, $result['resolved']);
    $suite->same(1, $result['invalid_number']);
    $suite->same(1, $result['domain_mismatch']);
    $suite->same(3, $result['message_rows']);
    $suite->same(1, $result['locally_deleted_sessions']);
    $suite->same(1, $result['local_read_overrides']);
    $suite->same($result, $inventory->inspect());
    $suite->throws(static fn () => $pdo->exec('DELETE FROM sessions_cache'));
    $pdo->commit();
    $suite->same(3, (int) $pdo->query('SELECT COUNT(*) FROM sessions_cache')->fetchColumn());
    $pdo->exec('PRAGMA query_only = OFF');
    $pdo->exec('DELETE FROM provider_identity_memberships WHERE user_id=1');
    $suite->same(2, $inventory->inspect()['missing_membership']);
    $pdo->exec('DELETE FROM user_ns_links WHERE user_id=1');
    $suite->same(3, $inventory->inspect()['missing_owner_link']);
});

$suite->run('shared identity test fixtures accept Windows and Unix migration line endings', function () use ($suite): void {
    $sql = (string) file_get_contents(dirname(__DIR__) . '/database/migrations/001_core.sql');
    $unix = str_replace("\r\n", "\n", $sql);
    $windows = str_replace("\n", "\r\n", $unix);
    $suite->same(sharedIdentityFixtureCoreSql($unix), sharedIdentityFixtureCoreSql($windows));
    $suite->true(!str_contains(sharedIdentityFixtureCoreSql($windows), 'UNIQUE (ns_user, ns_domain)'));
});

$suite->run('unified inbox directory paginates authorized conversations across identities', function () use ($suite): void {
    // Test-only schema removes the legacy unique identity link; production sharing remains disabled.
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys=ON');
    $files = glob(dirname(__DIR__) . '/database/migrations/*.sql') ?: []; sort($files, SORT_STRING);
    foreach ($files as $file) {
        $sql = (string) file_get_contents($file);
        if (basename($file)==='001_core.sql') {
            $sql = sharedIdentityFixtureCoreSql($sql);
        }
        $pdo->exec($sql);
    }
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('actor','actor@example.invalid','hash','user','active','now','now'),
        ('bob-owner','bob@example.invalid','hash','user','active','now','now'),
        ('alice-owner','alice@example.invalid','hash','user','active','now','now'),
        ('outsider','outsider@example.invalid','hash','user','active','now','now');
        INSERT INTO user_ns_links (user_id,ns_user,ns_domain,timezone,created_at,updated_at) VALUES
        (1,'alice','example.invalid','UTC','now','now'),(2,'bob','second.invalid','UTC','now','now'),
        (3,'alice','example.invalid','UTC','now','now'),(4,'eve','other.invalid','UTC','now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at)
            SELECT 1,id,'now','now' FROM provider_identities WHERE ns_user='bob';
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES
        ('15557654321','example.invalid','alice','Support',1,'now','now'),
        ('15550002222','second.invalid','bob','Sales',1,'now','now'),
        ('15550003333','example.invalid','alice','Private',1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,1,'now'),(1,2,'now'),(2,2,'now'),(3,1,'now'),(3,3,'now');
        INSERT INTO sessions_cache (owner_user_id,ns_domain,session_id,remote,smsani,last_timestamp,last_mesg,last_status,created_at,updated_at) VALUES
        (3,'example.invalid','zeta','15551234567','15557654321','2026-01-02T00:00:00Z','Visible A','unread','now','now'),
        (3,'example.invalid','same','15551234567','15557654321','2026-01-01T00:00:00Z','Visible B','read','now','now'),
        (2,'second.invalid','same','15551234567','15550002222','2026-01-01T00:00:00Z','Visible C','unread','now','now'),
        (3,'example.invalid','private','15551234567','15550003333','2026-01-03T00:00:00Z','SECRET private','unread','now','now'),
        (3,'example.invalid','unknown','15551234567','','2026-01-03T00:00:00Z','SECRET unknown','unread','now','now'),
        (1,'example.invalid','duplicate','15551234567','15557654321','2026-01-03T00:00:00Z','SECRET duplicate A','read','now','now'),
        (3,'example.invalid','duplicate','15551234567','15557654321','2026-01-03T00:00:00Z','SECRET duplicate B','read','now','now');
        INSERT INTO messages (owner_user_id,session_id,ns_message_id,direction,text,occurred_at,created_at,updated_at) VALUES
        (3,'zeta','latest-zeta','inbound','Newest preview','2026-01-03T00:00:00Z','now','now')");
    $canonical = new CanonicalHistoryResolver($pdo);
    $aliceIdentity = (int) $pdo->query("SELECT id FROM provider_identities WHERE ns_user='alice'")->fetchColumn();
    $bobIdentity = (int) $pdo->query("SELECT id FROM provider_identities WHERE ns_user='bob'")->fetchColumn();
    $suite->same(['status' => 'duplicate_owners'], $canonical->resolve($aliceIdentity, 'duplicate'));
    $suite->throws(static fn () => (new CanonicalHistoryPlan($pdo))->inspect($aliceIdentity, 'duplicate'));
    $inventory = (new CanonicalHistoryInventory($pdo))->inspect();
    $suite->same(2, $inventory['duplicate_owners']); // counts both conflicting session rows
    $suite->same(1, $inventory['invalid_number']);
    $suite->same(['status' => 'resolved', 'owner_user_id' => 3, 'sms_number_id' => 1], $canonical->resolve($aliceIdentity, 'same'));
    $suite->same(['status' => 'resolved', 'owner_user_id' => 2, 'sms_number_id' => 2], $canonical->resolve($bobIdentity, 'same'));
    $pdo->exec("DELETE FROM provider_identity_memberships WHERE user_id=1 AND identity_id=$aliceIdentity");
    $suite->same(['status' => 'duplicate_owners'], $canonical->resolve($aliceIdentity, 'duplicate'));
    $pdo->exec("INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (1,$aliceIdentity,'now','now')");
    (new Seeder())->seedFirstUser($pdo,2); (new Seeder())->seedFirstUser($pdo,3);
    $directory = new \SmsApp\Messaging\SharedConversationDirectory($pdo);
    $first = $directory->page(1,'inbox','all',null,null,2);
    $suite->same(['zeta','same'], array_column($first['sessions'],'session_id'));
    $suite->same([3,3], array_column($first['sessions'],'owner_user_id'));
    $suite->same('Newest preview', $first['sessions'][0]['last_mesg']);
    $suite->same([1,1], array_column($first['sessions'],'sms_number_id'));
    $suite->true($first['has_more']);
    $second = $directory->page(1,'inbox','all',null,$first['next_cursor'],2);
    $suite->same(['same'], array_column($second['sessions'],'session_id'));
    $suite->same([2], array_column($second['sessions'],'owner_user_id'));
    $suite->same(false, $second['has_more']);
    $pdo->exec("WITH RECURSIVE seq(x) AS (SELECT 1 UNION ALL SELECT x+1 FROM seq WHERE x<101)
        INSERT INTO sessions_cache (owner_user_id,ns_domain,session_id,smsani,last_timestamp,last_mesg,created_at,updated_at)
        SELECT 3,'example.invalid','hidden-' || printf('%04d',x),'15550003333','2027-01-01T00:00:00Z','hidden','now','now' FROM seq");
    $suite->same(['zeta','same'], array_column($directory->page(1,'inbox','all',null,null,2)['sessions'],'session_id')); // scan past unauthorized candidates
    $pdo->exec("WITH RECURSIVE seq(x) AS (SELECT 102 UNION ALL SELECT x+1 FROM seq WHERE x<1001)
        INSERT INTO sessions_cache (owner_user_id,ns_domain,session_id,smsani,last_timestamp,last_mesg,created_at,updated_at)
        SELECT 3,'example.invalid','hidden-' || printf('%04d',x),'15550003333','2027-01-01T00:00:00Z','hidden','now','now' FROM seq");
    $suite->throws(static fn () => $directory->page(1)); // bounded scan fails closed, no partial page
    $suite->same(false, $pdo->inTransaction());
    $pdo->exec("DELETE FROM sessions_cache WHERE session_id LIKE 'hidden-%'");
    $suite->same([2], array_column($directory->page(1,'inbox','all',2)['sessions'],'owner_user_id'));
    $suite->same(['zeta','same'], array_column($directory->page(1,'inbox','unread')['sessions'],'session_id'));
    $suite->same([], $directory->page(4)['sessions']);
    $reply = new \SmsApp\Messaging\SharedReplySender($pdo);
    $suite->same('alice', $reply->resolve(1,3,'zeta',1)['owner_ns_user'] ?? null);
    $bobSender = $reply->resolve(1,2,'same',2);
    $suite->same('bob', $bobSender['owner_ns_user'] ?? null);
    $suite->same('second.invalid', $bobSender['ns_domain'] ?? null);
    $suite->same(null, $reply->resolve(1,3,'zeta',2)); // must use the conversation's actual number
    $suite->same(null, $reply->resolve(4,3,'zeta',1));
    $suite->throws(static fn () => $directory->page(1,'inbox','all',null,'invalid!'));
    $suite->throws(static fn () => $directory->page(1,'not-a-folder'));
    $shared = new \SmsApp\Messaging\SharedInboxService($pdo);
    $shared->moveToFolder(1,3,'zeta','spam');
    $suite->same(['zeta'], array_column($directory->page(1,'spam')['sessions'],'session_id'));
    $suite->same(['same','same'], array_column($directory->page(1)['sessions'],'session_id'));
    $pdo->exec('DELETE FROM user_numbers WHERE user_id=1 AND sms_number_id=2');
    $suite->same(null, $reply->resolve(1,2,'same',2));
    $suite->same([3], array_column($directory->page(1)['sessions'],'owner_user_id'));
    $suite->same([], $directory->page(1,'inbox','all',2)['sessions']);
    $pdo->exec("UPDATE users SET status='disabled' WHERE id=1");
    $suite->same([], $directory->page(1)['sessions']);
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('shared inbox operations act on one conversation and reject revoked or unrelated users', function () use ($suite): void {
    // Test-only schema permits a duplicate provider link. Production still blocks it.
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $files = glob(dirname(__DIR__) . '/database/migrations/*.sql') ?: [];
    sort($files, SORT_STRING);
    foreach ($files as $file) {
        $sql = (string) file_get_contents($file);
        if (basename($file) === '001_core.sql') {
            $sql = sharedIdentityFixtureCoreSql($sql);
        }
        $pdo->exec($sql);
    }
    $pdo->exec("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('owner','owner@example.invalid','hash','user','active','now','now'),
        ('shared','shared@example.invalid','hash','user','active','now','now'),
        ('other','other@example.invalid','hash','user','active','now','now');
        INSERT INTO user_ns_links (user_id,ns_user,ns_domain,timezone,created_at,updated_at) VALUES
        (1,'alice','example.invalid','UTC','now','now'), (2,'alice','example.invalid','UTC','now','now'), (3,'bob','example.invalid','UTC','now','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at) VALUES
        ('15557654321','example.invalid','alice','shared',1,'now','now'), ('15550003333','example.invalid','alice','private',1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,1,'now'),(1,2,'now'),(2,1,'now');
        INSERT INTO sessions_cache (owner_user_id,ns_domain,session_id,remote,smsani,last_status,created_at,updated_at) VALUES
        (1,'example.invalid','shared-session','15551234567','15557654321','unread','now','now'),
        (1,'example.invalid','private-session','15551234567','15550003333','unread','now','now');
        INSERT INTO messages (owner_user_id,session_id,ns_message_id,direction,text,occurred_at,created_at,updated_at) VALUES
        (1,'shared-session','shared-message','inbound','shared history','2026-01-01T00:00:00Z','now','now'),
        (1,'private-session','private-message','inbound','private history','2026-01-01T00:00:00Z','now','now')");
    (new Seeder())->seedFirstUser($pdo, 1);
    $shared = new \SmsApp\Messaging\SharedInboxService($pdo);
    $filters = ['folder'=>'inbox', 'q'=>'', 'status'=>'all', 'type'=>'all'];
    $one = $shared->thread(1,1,'shared-session',$filters);
    $two = $shared->thread(2,1,'shared-session',$filters);
    $suite->same('shared history', $one['messages'][0]['text']);
    $suite->same($one['messages'], $two['messages']);
    $suite->same('shared history', $shared->conversationSnapshot(2,1,'shared-session')['messages'][0]['text']);
    $suite->throws(static fn () => $shared->conversationSnapshot(2,1,'private-session'));
    $pdo->exec("INSERT INTO media (owner_user_id,message_id,original_name,mime_type,extension,original_path,compressed_path,thumbnail_path,original_size,compressed_size,sha256,created_at) VALUES
        (1,(SELECT id FROM messages WHERE ns_message_id='shared-message'),'shared.jpg','image/jpeg','jpg','missing','missing','missing',1,1,'hash','now'),
        (1,(SELECT id FROM messages WHERE ns_message_id='private-message'),'private.jpg','image/jpeg','jpg','missing','missing','missing',1,1,'hash','now'),
        (1,NULL,'unlinked.jpg','image/jpeg','jpg','missing','missing','missing',1,1,'hash','now'),
        (1,NULL,'linked.jpg','image/jpeg','jpg','missing','missing','missing',1,1,'hash','now');
        INSERT INTO message_media (owner_user_id,message_id,media_id,created_at) SELECT 1,id,4,'now' FROM messages WHERE ns_message_id='shared-message'");
    $suite->same(null, $shared->mediaPreview(2,1,'shared-session',1)); // authorized, but private file is absent
    $suite->same(null, $shared->mediaDownload(2,1,'shared-session',4)); // separate message_media link
    $dir = Paths::path('storage','media','1');
    $createdDir = !is_dir($dir);
    if ($createdDir && !mkdir($dir,0700,true) && !is_dir($dir)) throw new RuntimeException('Could not create test directory.');
    $token = bin2hex(random_bytes(16));
    $compressed = Paths::path('storage','media','1',$token . '-compressed.jpg');
    $thumbnail = Paths::path('storage','media','1',$token . '-thumb.jpg');
    try {
        file_put_contents($compressed, 'sample-image'); file_put_contents($thumbnail, 'sample-thumb');
        $mediaInsert = $pdo->prepare("INSERT INTO media (owner_user_id,message_id,original_name,mime_type,extension,original_path,compressed_path,thumbnail_path,original_size,compressed_size,sha256,created_at)
            SELECT 1,id,'test.jpg','image/jpeg','jpg',:original,:compressed,:thumbnail,12,12,'hash','now' FROM messages WHERE ns_message_id='shared-message'");
        $mediaInsert->execute([':original'=>'storage/media/1/'.$token.'-original.jpg', ':compressed'=>'storage/media/1/'.$token.'-compressed.jpg', ':thumbnail'=>'storage/media/1/'.$token.'-thumb.jpg']);
        $fileId = (int) $pdo->lastInsertId();
        $suite->same('sample-thumb', $shared->mediaPreview(2,1,'shared-session',$fileId)['bytes'] ?? null);
        $suite->same('sample-image', $shared->mediaDownload(2,1,'shared-session',$fileId)['bytes'] ?? null);
        $suite->throws(static fn () => $shared->mediaDownload(3,1,'shared-session',$fileId));
    } finally {
        @unlink($compressed); @unlink($thumbnail);
        if ($createdDir && count(scandir($dir) ?: []) <= 2) @rmdir($dir);
    }
    $suite->throws(static fn () => $shared->mediaPreview(2,1,'shared-session',2)); // same owner, different number
    $suite->throws(static fn () => $shared->mediaDownload(2,1,'shared-session',3)); // unattached upload
    $pdo->exec("UPDATE messages SET deleted_at='now' WHERE ns_message_id='shared-message'");
    $suite->throws(static fn () => $shared->mediaPreview(2,1,'shared-session',1));
    $pdo->exec("UPDATE messages SET deleted_at=NULL WHERE ns_message_id='shared-message'");
    $reply = new \SmsApp\Messaging\SharedReplySender($pdo);
    $suite->same('alice', $reply->resolve(2,1,'shared-session',1)['owner_ns_user'] ?? null);
    $suite->same(null, $reply->resolve(2,1,'shared-session',2));
    $suite->same(null, $reply->resolve(2,1,'private-session',2));
    $pdo->exec('UPDATE sms_numbers SET active=0 WHERE id=1');
    $suite->same(null, $reply->resolve(2,1,'shared-session',1));
    $pdo->exec('UPDATE sms_numbers SET active=1 WHERE id=1');
    $preferences = new NotificationService($pdo);
    $preferences->savePreferences(1,true); $preferences->savePreferences(2,true); $preferences->savePreferences(3,true);
    $eligibility = new \SmsApp\Messaging\SharedNotificationEligibility($pdo);
    $messageId = (int) $pdo->query("SELECT id FROM messages WHERE ns_message_id='shared-message'")->fetchColumn();
    $expectedRecipients = [['user_id'=>1,'email'=>'owner@example.invalid'], ['user_id'=>2,'email'=>'shared@example.invalid']];
    $suite->same($expectedRecipients, $eligibility->recipients(1,$messageId));
    $suite->same($expectedRecipients, $eligibility->recipients(1,$messageId)); // no duplicate recipients on repeated events
    $suite->same([], $eligibility->recipients(3,$messageId)); // wrong message owner
    $pdo->exec("UPDATE messages SET direction='outbound' WHERE id=$messageId");
    $suite->same([], $eligibility->recipients(1,$messageId));
    $pdo->exec("UPDATE messages SET direction='inbound', deleted_at='now' WHERE id=$messageId");
    $suite->same([], $eligibility->recipients(1,$messageId));
    $pdo->exec("UPDATE messages SET deleted_at=NULL WHERE id=$messageId");
    $pdo->exec("UPDATE users SET email='invalid' WHERE id=2");
    $suite->same([['user_id'=>1,'email'=>'owner@example.invalid']], $eligibility->recipients(1,$messageId));
    $pdo->exec("UPDATE users SET email='shared@example.invalid' WHERE id=2");
    $pdo->exec("INSERT INTO sessions_cache (owner_user_id,ns_domain,session_id,smsani,created_at,updated_at) VALUES (2,'example.invalid','shared-session','15557654321','now','now')");
    $suite->same([], $eligibility->recipients(1,$messageId)); // duplicated owner records must be reconciled first
    $suite->same(null, $reply->resolve(2,1,'shared-session',1));
    $suite->throws(static fn () => $shared->conversationSnapshot(2,1,'shared-session'));
    $pdo->exec("DELETE FROM sessions_cache WHERE owner_user_id=2 AND session_id='shared-session'");
    $preferences->savePreferences(2,false);
    $suite->same([['user_id'=>1,'email'=>'owner@example.invalid']], $eligibility->recipients(1,$messageId));
    $preferences->savePreferences(2,true);
    $pdo->exec("UPDATE users SET status='disabled' WHERE id=2");
    $suite->same([['user_id'=>1,'email'=>'owner@example.invalid']], $eligibility->recipients(1,$messageId));
    $pdo->exec("UPDATE users SET status='active' WHERE id=2");
    $suite->throws(static fn () => $shared->thread(2,1,'private-session',$filters));
    $suite->throws(static fn () => $shared->thread(3,1,'shared-session',$filters));
    $shared->setReadStatus(2,1,'shared-session',false);
    $suite->same('read', $shared->thread(1,1,'shared-session',$filters)['session']['current_status']);
    $shared->setReadStatus(1,1,'shared-session',true);
    $suite->same('unread', $shared->thread(2,1,'shared-session',$filters)['session']['current_status']);
    $shared->moveToFolder(2,1,'shared-session','spam');
    $suite->same(null, $shared->thread(1,1,'shared-session',$filters)['session']);
    $spam = array_replace($filters, ['folder'=>'spam']);
    $suite->same('spam', $shared->thread(1,1,'shared-session',$spam)['session']['current_folder_key']);
    $shared->moveToFolder(1,1,'shared-session','deleted');
    $deleted = array_replace($filters, ['folder'=>'deleted']);
    $suite->same('deleted', $shared->thread(2,1,'shared-session',$deleted)['session']['current_folder_key']);
    $shared->moveToFolder(2,1,'shared-session','inbox');
    $pdo->exec('DELETE FROM user_numbers WHERE user_id=2 AND sms_number_id=1');
    $suite->same(null, $reply->resolve(2,1,'shared-session',1));
    $suite->same([['user_id'=>1,'email'=>'owner@example.invalid']], $eligibility->recipients(1,$messageId));
    $suite->throws(static fn () => $shared->conversationSnapshot(2,1,'shared-session'));
    $suite->throws(static fn () => $shared->mediaPreview(2,1,'shared-session',1));
    $suite->throws(static fn () => $shared->thread(2,1,'shared-session',$filters));
    $suite->throws(static fn () => $shared->setReadStatus(2,1,'shared-session',false));
    $suite->throws(static fn () => $shared->moveToFolder(2,1,'shared-session','deleted'));
    $suite->same('unread', $shared->thread(1,1,'shared-session',$filters)['session']['current_status']);
    $suite->same('inbox', $shared->thread(1,1,'shared-session',$filters)['session']['current_folder_key']);
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('disabled users cannot send previously queued messages', function () use ($suite): void {
    $pdo = phase4Database();
    $media = new MediaStorage($pdo);
    $service = new OutboundService($pdo, $media);
    $queued = $service->createScheduledMessage(1, '15557654321', ['15551234567'], 'Stop when disabled', null, null, '', $service->preferences(1));
    $pdo->exec("UPDATE users SET status='disabled' WHERE id=1");
    $suite->same([], $service->senderNumbers(1));
    $provider = new FakeMessagingProvider();
    $result = (new OutboundWorker($pdo, $provider, $media))->sendScheduledMessageImmediately(1, (int) $queued['id']);
    $suite->same('failed', $result['status']);
    $suite->same([], $provider->calls);
});

$suite->run('legacy outbound sender checks deny disabled users and revoked assignments consistently', function () use ($suite): void {
    $pdo = phase4Database();
    $access = new SenderAccess($pdo);
    $media = new MediaStorage($pdo);
    $service = new OutboundService($pdo, $media);
    $number = '15557654321';
    $resolved = $access->senderForSending(1,$number);
    $suite->same($service->senderNumbers(1)[0], $resolved);
    $suite->same(null, $access->senderForSending(1,"15557654321' OR 1=1 --"));
    $suite->same(null, $access->senderForSending(0,$number));
    $queued = $service->createScheduledMessage(1,$number,['15551234567'],'test message',null,null,'',$service->preferences(1));
    $pdo->exec("UPDATE users SET status='disabled' WHERE id=1");
    $suite->same(null, $access->senderForSending(1,$number));
    $suite->same([], $service->senderNumbers(1));
    $suite->throws(static fn () => $service->recordConsent(1,$number,'15551234567','opted_in','web','permission granted',''));
    $suite->throws(static fn () => $service->createScheduledMessage(1,$number,['15551234567'],'test message',null,null,'',$service->preferences(1)));
    $suite->throws(static fn () => $service->createCampaign(1,'test',$number,['15551234567'],'test message',null,'',5,true,$service->preferences(1)));
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM consent_log')->fetchColumn());
    $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM campaigns')->fetchColumn());
    $provider = new FakeMessagingProvider();
    $worker = new OutboundWorker($pdo,$provider,$media);
    $worker->run(10,new DateTimeImmutable($queued['scheduled_at'],new DateTimeZone('UTC')));
    $suite->same(0, count($provider->calls));
    $suite->same('failed', $pdo->query('SELECT status FROM scheduled_messages WHERE id='.(int)$queued['id'])->fetchColumn());
    $pdo->exec("UPDATE users SET status='active' WHERE id=1");
    $queued = $service->createScheduledMessage(1,$number,['15551234567'],'second message',null,null,'',$service->preferences(1));
    $pdo->exec('DELETE FROM user_numbers WHERE user_id=1 AND sms_number_id=1');
    $suite->same(null, $access->senderForSending(1,$number));
    $suite->throws(static fn () => $service->createScheduledMessage(1,$number,['15551234567'],'test message',null,null,'',$service->preferences(1)));
    $worker->run(10,new DateTimeImmutable($queued['scheduled_at'],new DateTimeZone('UTC')));
    $suite->same(0, count($provider->calls));
    $suite->same('failed', $pdo->query('SELECT status FROM scheduled_messages WHERE id='.(int)$queued['id'])->fetchColumn());
    $pdo->exec("INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (1,1,'now'); UPDATE sms_numbers SET active=0 WHERE id=1");
    $suite->same(null, $access->senderForSending(1,$number));
    $suite->throws(static fn () => $service->createScheduledMessage(1,$number,['15551234567'],'test',null,null,'',$service->preferences(1)));
    $pdo->exec("UPDATE sms_numbers SET active=1,ns_domain='wrong.invalid' WHERE id=1");
    $suite->same(null, $access->senderForSending(1,$number));
    $suite->throws(static fn () => $service->createScheduledMessage(1,$number,['15551234567'],'test',null,null,'',$service->preferences(1)));
    $suite->same([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
});

$suite->run('sender access centralizes assignment, provider identity and active checks', function () use ($suite): void {
    $pdo = phase4Database();
    insertPhase5AdditionalSender($pdo, 1, '15550003333', 'Inactive');
    $pdo->exec("UPDATE sms_numbers SET active = 0 WHERE ns_number = '15550003333'");
    $other = insertPhase5Owner($pdo, 'access-other', 'access-other@example.invalid', 'bob', 'example.invalid', '15550004444');
    $pdo->exec("INSERT INTO user_numbers (user_id, sms_number_id, assigned_at) VALUES ($other, 1, 'now')");
    $access = new SenderAccess($pdo);
    $suite->same(['15557654321'], array_column($access->assignedNumbers(1), 'ns_number'));
    $suite->same(2, count($access->assignedNumbers(1, false)));
    $suite->same(['15550004444'], array_column($access->assignedNumbers($other), 'ns_number'));
    $suite->same($access->assignedNumbers(1), (new OutboundService($pdo, new MediaStorage($pdo)))->senderNumbers(1));
    $suite->same($access->assignedNumbers(1, false), (new InboxService($pdo))->assignedNumbers(1));
});

$suite->run('inbox filters conversations by assigned local number with owner isolation', function () use ($suite): void {
    $pdo = phase4Database();
    (new Seeder())->seedFirstUser($pdo, 1);
    insertPhase5AdditionalSender($pdo, 1, '15550003333', 'Second line');
    $other = insertPhase5Owner($pdo, 'filter-other', 'filter-other@example.invalid', 'bob', 'other.invalid', '15550004444');
    (new Seeder())->seedFirstUser($pdo, $other);
    $insert = $pdo->prepare("INSERT INTO sessions_cache (owner_user_id, ns_domain, session_id, remote, smsani, last_timestamp, last_status, last_mesg_type, created_at, updated_at)
        VALUES (:owner, 'example.invalid', :session, :remote, :sms, :stamp, :status, :type, 'now', 'now')");
    foreach ([[1, 'a1', '+1 (555) 765-4321', '2026-01-04T00:00:00Z', 'unread', 'sms'], [1, 'a2', '15557654321', '2026-01-03T00:00:00Z', 'read', 'mms'], [1, 'b1', '15550003333', '2026-01-02T00:00:00Z', 'unread', 'sms'], [$other, 'other', '15557654321', '2026-01-01T00:00:00Z', 'unread', 'sms'], [1, 'remote-only', '', '2026-01-01T00:00:00Z', 'unread', 'sms']] as [$owner, $session, $sms, $stamp, $status, $type]) {
        $insert->execute([':owner' => $owner, ':session' => $session, ':remote' => '15557654321', ':sms' => $sms, ':stamp' => $stamp, ':status' => $status, ':type' => $type]);
    }
    $inbox = new InboxService($pdo);
    $folders = $inbox->foldersForOwner(1);
    $suite->same(2, count($inbox->assignedNumbers(1)));
    $filters = $inbox->normalizeFilters(['number' => '15557654321'], $folders);
    $first = $inbox->pageSessions(1, $filters, null, 1);
    $suite->same(['a1'], array_column($first['sessions'], 'session_id'));
    $suite->true($first['has_more']);
    $suite->same(['a2'], array_column($inbox->pageSessions(1, $filters, $first['next_cursor'], 1)['sessions'], 'session_id'));
    $suite->same(null, $inbox->thread(1, 'b1', $filters)['session']);
    $suite->same('a1', $inbox->thread(1, 'a1', $filters)['session']['session_id']);
    $suite->same(['b1'], array_column($inbox->pageSessions(1, $inbox->normalizeFilters(['number' => '15550003333', 'status' => 'unread', 'type' => 'sms'], $folders))['sessions'], 'session_id'));
    $suite->same([], $inbox->pageSessions(1, $inbox->normalizeFilters(['number' => '15550004444'], $folders))['sessions']);
    $suite->throws(static fn () => $inbox->normalizeFilters(['number' => ['15557654321']], $folders));
    $oldSession = $_SESSION;
    $_SESSION = ['user_id' => 1, 'auth_version' => 1, 'last_activity' => time()];
    try {
        $provider = new FakeMessagingProvider();
        $sync = new MessageSyncService($pdo, $provider, new WebhookEventProcessor($pdo, new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES))));
        $controller = new \SmsApp\Http\Controllers\InboxController($inbox, new OutboundService($pdo, new MediaStorage($pdo)), $sync, new Auth($pdo, new Csrf()), new View(dirname(__DIR__) . '/app/views'), 'Test');
        $response = $controller->index(new Request('GET', '/app/inbox', ['number' => '15557654321', 'session' => 'a1'], [], [], '', ''));
        $suite->true(str_contains($response->body, 'id="inbox-number-filter"'));
        $suite->true(str_contains($response->body, 'value="15557654321" selected'));
        $suite->true(str_contains($response->body, 'name="return_number" value="15557654321"'));
        $suite->true(str_contains($response->body, 'number=15557654321'));
        $action = new Request('POST', '/app/inbox/action', [], ['session_id' => 'a1', 'action' => 'unread', 'folder' => 'inbox', 'number' => '15557654321', 'return_session' => 'a1'], [], '', '');
        $suite->true(str_contains($controller->action($action)->headers['Location'], 'number=15557654321'));
    } finally { $_SESSION = $oldSession; }
    $inbox->moveToFolder(1, 'a1', 'spam');
    $suite->same(['a1'], array_column($inbox->pageSessions(1, $inbox->normalizeFilters(['number' => '15557654321', 'folder' => 'spam'], $folders))['sessions'], 'session_id'));
    $pdo->exec("DELETE FROM user_numbers WHERE user_id = 1 AND sms_number_id = 1");
    $suite->same([], $inbox->pageSessions(1, $filters)['sessions']);
});

$suite->run('inbox number filter matches provider formats and missing session numbers safely', function () use ($suite): void {
    $pdo = phase4Database();
    (new Seeder())->seedFirstUser($pdo, 1);
    $insert = $pdo->prepare("INSERT INTO sessions_cache (owner_user_id, ns_domain, session_id, remote, smsani, last_timestamp, last_status, created_at, updated_at)
        VALUES (1, 'example.invalid', :id, '15557654321', :sms, '2026-01-01T00:00:00Z', 'unread', 'now', 'now')");
    foreach (['ten-digit' => '5557654321', 'inbound' => '', 'outbound' => '', 'remote-only' => '', 'deleted-message' => '', 'other-line' => '15550003333'] as $id => $sms) {
        $insert->execute([':id' => $id, ':sms' => $sms]);
    }
    $message = $pdo->prepare("INSERT INTO messages (owner_user_id, session_id, ns_message_id, direction, from_num, to_num, occurred_at, deleted_at, created_at, updated_at)
        VALUES (1, :session, :message, :direction, :from, :to, '2026-01-01T00:00:00Z', :deleted, 'now', 'now')");
    foreach ([['inbound', 'inbound', '15551234567', '(555) 765-4321', null], ['outbound', 'outbound', '+1 555 765 4321', '15551234567', null], ['remote-only', 'inbound', '15557654321', '15550003333', null], ['deleted-message', 'inbound', '15551234567', '15557654321', '2026-01-02'], ['other-line', 'inbound', '15551234567', '15557654321', null]] as [$id, $direction, $from, $to, $deleted]) {
        $message->execute([':session' => $id, ':message' => 'filter-' . $id, ':direction' => $direction, ':from' => $from, ':to' => $to, ':deleted' => $deleted]);
    }
    $inbox = new InboxService($pdo);
    $filters = $inbox->normalizeFilters(['number' => '15557654321'], $inbox->foldersForOwner(1));
    $ids = array_column($inbox->pageSessions(1, $filters)['sessions'], 'session_id');
    sort($ids);
    $suite->same(['inbound', 'outbound', 'ten-digit'], $ids);
    $suite->same('inbound', $inbox->thread(1, 'inbound', $filters)['session']['session_id']);
    $suite->same(null, $inbox->thread(1, 'other-line', $filters)['session']);
    $processor = new WebhookEventProcessor($pdo, new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $suite->true($processor->applyReconciledSession(1, ['ns_user' => 'alice', 'ns_domain' => 'example.invalid'], ['messagesession-id' => 'alias', 'messagesession-smsani' => '5557654321', 'domain' => 'example.invalid', 'user' => 'alice'], '2026-01-01T00:00:00Z'));
    $suite->same('alias', $inbox->thread(1, 'alias', $filters)['session']['session_id']);
    $pdo->exec("UPDATE sms_numbers SET ns_number = '5557654321' WHERE id = 1");
    $tenDigitFilter = $inbox->normalizeFilters(['number' => '5557654321'], $inbox->foldersForOwner(1));
    $suite->same('outbound', $inbox->thread(1, 'outbound', $tenDigitFilter)['session']['session_id']);
});

$suite->run('inbox replies refresh provider messages without replaying an accepted send', function () use ($suite): void {
    $pdo = phase4Database();
    (new Seeder())->seedFirstUser($pdo, 1);
    $pdo->exec("INSERT INTO sessions_cache (owner_user_id,ns_domain,session_id,remote,smsani,created_at,updated_at)
        VALUES (1,'example.invalid','reply-sync','15551234567','15557654321','now','now')");
    $provider = new FakeMessagingProvider();
    $provider->sendOutcomes = [['message-id' => 'reply-sync-provider']];
    $provider->messagesBySession['reply-sync'] = [[
        'id' => 'reply-sync-provider', 'messagesession-id' => 'reply-sync', 'domain' => 'example.invalid', 'user' => 'alice',
        'direction' => 'outbound', 'type' => 'sms', 'status' => 'sent', 'text' => 'hello there',
        'from-number' => '15557654321', 'terminating-number' => '15551234567', 'timestamp' => gmdate('Y-m-d\TH:i:s\Z')
    ]];
    $processor = new WebhookEventProcessor($pdo, new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $sync = new MessageSyncService($pdo, $provider, $processor);
    $savedSession = $_SESSION;
    $_SESSION = ['user_id' => 1, 'auth_version' => 1, 'last_activity' => time()];
    try {
        $controller = new OutboundController($pdo, new Auth($pdo, new Csrf()), new View(dirname(__DIR__) . '/app/views'), 'Test', $provider, $sync);
        $request = new Request('POST', '/app/outbound/message', [], ['sms_number' => '15557654321', 'recipients' => '15551234567',
            'body' => 'hello there', 'session_id' => 'reply-sync', 'return_to_inbox' => '1', 'return_session' => 'reply-sync'], [], '', '');
        $suite->same(303, $controller->queueMessage($request)->status);
        $suite->same(['sendMessage', 'listMessages'], array_column($provider->calls, 'operation'));
        $inbox = new InboxService($pdo);
        $thread = $inbox->thread(1, 'reply-sync', $inbox->normalizeFilters([], $inbox->foldersForOwner(1)));
        $suite->same('hello there', $thread['messages'][0]['text']);
        $suite->same('outbound-owner', $thread['messages'][0]['initiated_by_username']);
        $provider->calls = [];
        $provider->messagesBySession['reply-sync'] = 'simulate provider read failure';
        $suite->same(303, $controller->queueMessage($request)->status);
        $suite->same(['sendMessage', 'listMessages'], array_column($provider->calls, 'operation'));
        $suite->same('sent', $pdo->query('SELECT status FROM scheduled_messages ORDER BY id DESC LIMIT 1')->fetchColumn());
    } finally { $_SESSION = $savedSession; }
});

$suite->run('inbox attribution requires one sent same-owner provider ID match', function () use ($suite): void {
    $pdo = phase4Database();
    (new Seeder())->seedFirstUser($pdo, 1);
    $pdo->exec("INSERT INTO sessions_cache (owner_user_id,ns_domain,session_id,remote,smsani,created_at,updated_at)
        VALUES (1,'example.invalid','attribution-session','15551234567','15557654321','now','now')");
    $pdo->exec("INSERT INTO messages (owner_user_id,session_id,ns_message_id,direction,text,occurred_at,created_at,updated_at)
        VALUES (1,'attribution-session','provider-123','outbound','hello','2026-01-01T00:00:00Z','now','now')");
    $service = new OutboundService($pdo, new MediaStorage($pdo));
    $job = $service->createScheduledMessage(1, '15557654321', ['15551234567'], 'hello', null, null, '', $service->preferences(1), 1);
    $jobId = (int) $job['id'];
    $inbox = new InboxService($pdo);
    $filters = $inbox->normalizeFilters([], $inbox->foldersForOwner(1));
    $sender = static function () use ($inbox, $filters): mixed {
        $thread = $inbox->thread(1, 'attribution-session', $filters);
        return $thread['messages'][0]['initiated_by_username'] ?? null;
    };
    $suite->same(null, $sender());
    $pdo->exec("UPDATE scheduled_messages SET provider_message_id='provider-123' WHERE id=$jobId");
    $suite->same(null, $sender()); // queued is not evidence of a successful send
    $pdo->exec("UPDATE scheduled_messages SET status='sent', session_id='other-session' WHERE id=$jobId");
    $suite->same(null, $sender());
    $pdo->exec("UPDATE scheduled_messages SET session_id='attribution-session' WHERE id=$jobId");
    $suite->same('outbound-owner', $sender());
    $otherOwner = insertPhase5Owner($pdo, 'unrelated-attribution', 'unrelated-attribution@example.invalid', 'bob', 'elsewhere.invalid', '15550002222');
    $otherOwnerJob = $service->createScheduledMessage($otherOwner, '15550002222', ['15551234567'], 'other owner', null, null, '', $service->preferences($otherOwner), $otherOwner);
    $pdo->exec("UPDATE scheduled_messages SET status='sent', provider_message_id='provider-123' WHERE id=" . (int) $otherOwnerJob['id']);
    $suite->same('outbound-owner', $sender()); // another owner's queue cannot supply or disqualify attribution
    $pdo->exec("UPDATE scheduled_messages SET provider_message_id='different-id' WHERE id=$jobId");
    $suite->same(null, $sender()); // never use another owner's matching job
    $pdo->exec("UPDATE scheduled_messages SET provider_message_id='provider-123' WHERE id=$jobId");
    $pdo->exec("UPDATE users SET username='renamed', status='disabled' WHERE id=1");
    $suite->same('outbound-owner', $sender());
    $pdo->exec("UPDATE users SET status='active' WHERE id=1");
    $otherJob = $service->createScheduledMessage(1, '15557654321', ['15551234567'], 'second', null, null, '', $service->preferences(1));
    $pdo->exec("UPDATE scheduled_messages SET provider_message_id='provider-123' WHERE id=" . (int) $otherJob['id']);
    $suite->same(null, $sender()); // duplicate provider IDs are ambiguous, even if one job is unattributed
    $pdo->exec('DELETE FROM scheduled_messages WHERE id=' . (int) $otherJob['id']);
    $pdo->exec("UPDATE messages SET direction='inbound' WHERE ns_message_id='provider-123'");
    $suite->same(null, $sender());
    $pdo->exec("UPDATE messages SET direction='outbound' WHERE ns_message_id='provider-123'");
    $pdo->exec("UPDATE scheduled_messages SET initiated_by_username='<Maria>' WHERE id=$jobId");
    $suite->same('<Maria>', $sender());
    $provider = new FakeMessagingProvider();
    $processor = new WebhookEventProcessor($pdo, new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $sync = new MessageSyncService($pdo, $provider, $processor);
    $savedSession = $_SESSION;
    $_SESSION = ['user_id' => 1, 'auth_version' => 1, 'last_activity' => time()];
    try {
        $controller = new InboxController($inbox, $service, $sync, new Auth($pdo, new Csrf()), new View(dirname(__DIR__) . '/app/views'), 'Test');
        $html = $controller->index(new Request('GET','/app/inbox',['session'=>'attribution-session'],[],[],'',''))->body;
        $suite->true(str_contains($html, 'Sent by &lt;Maria&gt;'));
        $suite->true(!str_contains($html, 'Sent by <Maria>'));
    } finally { $_SESSION = $savedSession; }
});

$suite->run('inbox clearly identifies the local SMS number or says it is unavailable', function () use ($suite): void {
    $pdo = phase4Database();
    (new Seeder())->seedFirstUser($pdo, 1);
    $pdo->exec("INSERT INTO sessions_cache (owner_user_id,ns_domain,session_id,remote,smsani,last_timestamp,created_at,updated_at) VALUES
        (1,'example.invalid','local-number-test','15551234567','+1 (555) 765-4321','2026-01-01T00:00:00Z','now','now'),
        (1,'example.invalid','unknown-number-test','15551234567','','2026-01-01T00:00:00Z','now','now')");
    $provider = new FakeMessagingProvider();
    $processor = new WebhookEventProcessor($pdo, new Crypto(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $inbox = new InboxService($pdo);
    $savedSession = $_SESSION;
    $_SESSION = ['user_id'=>1, 'auth_version'=>1, 'last_activity'=>time()];
    try {
        $controller = new InboxController($inbox, new OutboundService($pdo,new MediaStorage($pdo)), new MessageSyncService($pdo,$provider,$processor), new Auth($pdo,new Csrf()), new View(dirname(__DIR__) . '/app/views'), 'Test');
        $html = $controller->index(new Request('GET','/app/inbox',['session'=>'local-number-test'],[],[],'',''))->body;
        $suite->true(substr_count($html, 'SMS number: +1 (555) 765-4321') >= 2); // list and thread header
        $suite->true(str_contains($html, 'SMS number unavailable'));
        $suite->true(!str_contains($html, 'SMS number: 15551234567'));
        $unknown = $controller->index(new Request('GET','/app/inbox',['session'=>'unknown-number-test'],[],[],'',''))->body;
        $suite->true(substr_count($unknown, 'SMS number unavailable') >= 2);
    } finally { $_SESSION = $savedSession; }
});

$suite->run('inbox thread action icons retain accessible labels and form behavior', function () use ($suite): void {
    $render = static function (string $action, string $label, bool $iconOnly): string {
        $csrfToken = 'csrf-test';
        $filters = ['folder' => 'inbox', 'q' => '', 'status' => 'all', 'type' => 'all'];
        $sessionId = 'session-test'; $returnSession = 'session-test'; $sessionCursor = ''; $messageCursor = '';
        ob_start();
        require dirname(__DIR__) . '/app/views/partials/inbox-action.php';
        return (string) ob_get_clean();
    };
    foreach (['read' => 'Mark read', 'unread' => 'Mark unread', 'spam' => 'Spam', 'delete' => 'Delete', 'restore' => 'Restore'] as $action => $label) {
        $html = $render($action, $label, true);
        $suite->true(str_contains($html, 'aria-label="' . $label . '"'));
        $suite->true(str_contains($html, 'title="' . $label . '"'));
        $suite->true(str_contains($html, 'name="action" value="' . $action . '"'));
        $suite->true(str_contains($html, 'name="_csrf" value="csrf-test"'));
        $suite->true(str_contains($html, '<svg'));
        $suite->true(!str_contains($html, '>' . $label . '</button>'));
    }
    $menu = $render('spam', 'Move to Spam', false);
    $suite->true(str_contains($menu, 'Move to Spam'));
    $suite->true(!str_contains($menu, 'inbox-action-icon'));
    $view = file_get_contents(dirname(__DIR__) . '/app/views/inbox.php');
    $suite->true(is_string($view) && str_contains($view, 'aria-label="Export conversation"'));
    $suite->true(preg_match('/<summary title="Export conversation"[^>]*>.*?<\/summary>/s', (string) $view, $exportSummary) === 1);
    $suite->true(!str_contains($exportSummary[0], '<span>Export</span>'));
    $suite->true(!str_contains((string) $view, 'class="conversation-actions"'));
    $suite->true(str_contains((string) $view, "\$renderAction('spam', 'Spam', \$selectedSessionId, \$selectedSessionId, true)"));
    $suite->true(str_contains((string) $view, "\$renderAction('delete', 'Delete', \$selectedSessionId, \$selectedSessionId, true)"));
});

$suite->run('sender CSV filters, import, rollback, and spreadsheet safety', function () use ($suite): void {
    $pdo = phase4Database();
    $other = insertPhase5Owner($pdo, 'sender-csv-target', 'sender-csv@example.invalid', 'bob', 'other.invalid', '15550002222');
    $csv = new SenderNumberCsv($pdo);
    $suite->same(1, count($csv->directory(['number' => '76543', 'identity' => 'alice@example', 'assigned' => 'outbound-owner', 'status' => 'active'])));
    $suite->same(0, count($csv->directory(['identity' => 'bob', 'status' => 'inactive'])));
    $suite->same(1, count($csv->directory(['number' => '+1 (555) 765-4321'])));
    $suite->same(1, count($csv->directory(['q' => 'outbound-owner'])));
    $suite->same(1, count($csv->directory(['q' => 'alice@example.invalid'])));
    $pdo->exec("UPDATE sms_numbers SET label = '=DANGEROUS' WHERE id = 1");
    $export = $csv->export(['assigned' => 'outbound-owner']);
    $suite->true(str_contains($export, "'=DANGEROUS"));
    $suite->true(!str_contains($export, '15550002222'));
    $path = tempnam(sys_get_temp_dir(), 'sender-csv-');
    try {
        file_put_contents($path, "number,username,label,status\n15554443333,sender-csv-target,Help,active\n");
        $suite->same(1, $csv->import($path, 1, '127.0.0.1', 'test'));
        $suite->same(1, (int) $pdo->query("SELECT COUNT(*) FROM sms_numbers WHERE ns_number = '15554443333' AND owner_ns_user = 'bob'")->fetchColumn());
        $suite->same(1, (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'sms_number.imported'")->fetchColumn());
        // A broken identity mirror must fail closed and roll the entire CSV back.
        $pdo->exec('DELETE FROM provider_identity_memberships WHERE user_id = ' . $other);
        file_put_contents($path, "number,username,label,status\n15554449999,sender-csv-target,Nope,active\n");
        $suite->throws(static fn () => $csv->import($path, 1, '', ''));
        $suite->same(0, (int) $pdo->query("SELECT COUNT(*) FROM sms_numbers WHERE ns_number = '15554449999'")->fetchColumn());
        $pdo->exec('UPDATE user_ns_links SET updated_at = updated_at WHERE user_id = ' . $other);
        // Migration 016 recreates a missing legacy mirror on link update.
        $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM provider_identity_memberships WHERE user_id = ' . $other)->fetchColumn());
        file_put_contents($path, "number,username,label,status\n15556667777,sender-csv-target,New,active\n15557654321,sender-csv-target,Transfer,active\n");
        $suite->throws(static fn () => $csv->import($path, 1, '', ''));
        $suite->same(0, (int) $pdo->query("SELECT COUNT(*) FROM sms_numbers WHERE ns_number = '15556667777'")->fetchColumn());
        $suite->same('alice', $pdo->query('SELECT owner_ns_user FROM sms_numbers WHERE id = 1')->fetchColumn());
        file_put_contents($path, "number,username,status\n15557654321,outbound-owner,inactive\n");
        $suite->throws(static fn () => $csv->import($path, 1, '', ''));
        $suite->same(1, (int) $pdo->query('SELECT active FROM sms_numbers WHERE id = 1')->fetchColumn());
        file_put_contents($path, "number,username\n15554443333,missing-user\n");
        $suite->throws(static fn () => $csv->import($path, 1, '', ''));
    } finally { if (is_string($path)) unlink($path); }
    $oldSession = $_SESSION;
    $pdo->exec("UPDATE users SET role = 'super_admin' WHERE id = 1");
    $_SESSION = ['user_id' => 1, 'auth_version' => 1, 'last_activity' => time()];
    try {
        $admin = new UserAdminController($pdo, new Auth($pdo, new Csrf()), new PasswordHasher(), new View(dirname(__DIR__) . '/app/views'), 'Test');
        $request = new Request('GET', '/admin/users', ['tab' => 'senders', 'assigned' => 'sender-csv-target', 'status' => 'active'], [], [], '', '');
        $page = $admin->index($request);
        $suite->true(str_contains($page->body, 'id="sender-search"'));
        $suite->true(str_contains($page->body, 'assigned=sender-csv-target&amp;status=active'));
        $suite->true(!str_contains($page->body, '15557654321'));
        $export = $admin->exportSmsNumbers($request);
        $suite->true(str_contains($export->body, '15550002222'));
        $suite->true(!str_contains($export->body, '15557654321'));
        $suite->same('no-store, private', $export->headers['Cache-Control']);
    } finally { $_SESSION = $oldSession; }
    $_SESSION = ['user_id' => $other, 'auth_version' => 1, 'last_activity' => time()];
    try {
        $controller = new UserAdminController($pdo, new Auth($pdo, new Csrf()), new PasswordHasher(), new View(dirname(__DIR__) . '/app/views'), 'Test');
        $request = new Request('GET', '/admin/sms-numbers/export', [], [], [], '', '');
        $suite->throws(static fn () => $controller->exportSmsNumbers($request));
        $suite->throws(static fn () => $controller->importSmsNumbers($request));
    } finally { $_SESSION = $oldSession; }
});

$suite->run('sender reassignment requires confirmation and revokes old access atomically', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("UPDATE users SET role = 'super_admin' WHERE id = 1");
    $other = insertPhase5Owner($pdo, 'transfer-target', 'target@example.invalid', 'bob', 'other.invalid', '15550002222');
    $oldSession = $_SESSION;
    $_SESSION = ['user_id' => 1, 'auth_version' => 1, 'last_activity' => time()];
    try {
        $controller = new UserAdminController($pdo, new Auth($pdo, new Csrf()), new PasswordHasher(), new View(dirname(__DIR__) . '/app/views'), 'Test');
        $request = static fn (array $form): Request => new Request('POST', '/admin/sms-numbers', [], $form, [], '127.0.0.1', 'test');
        $form = ['user_id' => (string) $other, 'ns_number' => '15557654321', 'label' => 'Transferred'];
        $controller->addSmsNumber($request($form));
        $suite->same('error', Flash::take()['type']);
        $suite->same('alice', $pdo->query('SELECT owner_ns_user FROM sms_numbers WHERE id = 1')->fetchColumn());
        $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE sms_number_id = 1 AND user_id = 1')->fetchColumn());
        $pdo->exec('DELETE FROM provider_identity_memberships WHERE user_id = ' . $other);
        $controller->addSmsNumber($request($form + ['confirm_transfer' => '1']));
        $suite->same('error', Flash::take()['type']);
        $suite->same('alice', $pdo->query('SELECT owner_ns_user FROM sms_numbers WHERE id = 1')->fetchColumn());
        $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE sms_number_id = 1 AND user_id = 1')->fetchColumn());
        $suite->same(0, (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'sms_number.transferred'")->fetchColumn());
        $pdo->exec("INSERT INTO provider_identity_memberships (user_id, identity_id, created_at, updated_at) SELECT $other, id, 'now', 'now' FROM provider_identities WHERE ns_user = 'bob' AND ns_domain = 'other.invalid'");
        $controller->addSmsNumber($request($form + ['confirm_transfer' => '1']));
        $suite->same('success', Flash::take()['type']);
        $number = $pdo->query('SELECT * FROM sms_numbers WHERE id = 1')->fetch();
        $suite->same('bob', $number['owner_ns_user']);
        $suite->same('other.invalid', $number['ns_domain']);
        $suite->same('Transferred', $number['label']);
        $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE sms_number_id = 1 AND user_id = 1')->fetchColumn());
        $suite->same(1, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE sms_number_id = 1 AND user_id = ' . $other)->fetchColumn());
        $outbound = new OutboundService($pdo, new MediaStorage($pdo));
        $suite->same(0, count($outbound->senderNumbers(1)));
        $suite->same(2, count($outbound->senderNumbers($other)));
        $suite->same(1, (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'sms_number.transferred'")->fetchColumn());
        $controller->addSmsNumber($request(['user_id' => '1', 'ns_number' => '15557654321', 'label' => 'Return', 'confirm_transfer' => '1']));
        $suite->same('success', Flash::take()['type']);
        $suite->same(0, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers WHERE sms_number_id = 1 AND user_id = ' . $other)->fetchColumn());
        $suite->same(1, count($outbound->senderNumbers(1)));
        $suite->same(1, count($outbound->senderNumbers($other)));
        $controller->addSmsNumber($request(['user_id' => '99999', 'ns_number' => '15557654321', 'label' => 'Bad', 'confirm_transfer' => '1']));
        $suite->same('error', Flash::take()['type']);
        $suite->same('alice', $pdo->query('SELECT owner_ns_user FROM sms_numbers WHERE id = 1')->fetchColumn());
        $_SESSION['user_id'] = $other;
        $nonAdmin = new UserAdminController($pdo, new Auth($pdo, new Csrf()), new PasswordHasher(), new View(dirname(__DIR__) . '/app/views'), 'Test');
        $suite->throws(static fn () => $nonAdmin->addSmsNumber($request($form + ['confirm_transfer' => '1'])));
        $suite->same('alice', $pdo->query('SELECT owner_ns_user FROM sms_numbers WHERE id = 1')->fetchColumn());
    } finally { $_SESSION = $oldSession; }
});

$suite->run('shared access review displays stored records without granting shared access', function () use ($suite): void {
    $pdo = phase4Database();
    $pdo->exec("UPDATE users SET role='super_admin' WHERE id=1;
        INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at) VALUES
        ('<review-user>','review@example.invalid','hash','user','disabled','now','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (2,1,'now','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at)
        VALUES ('15550003333','example.invalid','bob','other',0,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (2,1,'now'),(2,2,'now')");
    $pdo->exec('PRAGMA foreign_keys=OFF');
    $pdo->exec("INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (999,999,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (999,999,'now')");
    $pdo->exec('PRAGMA foreign_keys=ON');
    $directory = new \SmsApp\Administration\SharedAccessDirectory($pdo);
    $pdo->exec('PRAGMA query_only=ON');
    $result = $directory->inspect();
    $suite->same(false, $pdo->inTransaction());
    $suite->same(3, count($result['memberships']));
    $suite->same(4, count($result['assignments']));
    $suite->same(1, (int) $result['memberships'][0]['legacy_linked']);
    $suite->same(0, (int) $result['memberships'][1]['legacy_linked']);
    $suite->same(1, (int) $result['assignments'][1]['membership_found']);
    $suite->same(0, (int) $result['assignments'][2]['membership_found']);
    $suite->same(null, $result['memberships'][2]['username']);
    $suite->same(null, $result['assignments'][3]['ns_number']);
    $suite->same([], $result['memberships'][0]['review_reasons']);
    $suite->same(['Account not active','No matching legacy link'], $result['memberships'][1]['review_reasons']);
    $suite->same(['Missing account','Missing identity','No matching legacy link'], $result['memberships'][2]['review_reasons']);
    $suite->same([], $result['assignments'][0]['review_reasons']);
    $suite->same(['Account not active'], $result['assignments'][1]['review_reasons']);
    $suite->same(['Account not active','Number not active','No matching membership'], $result['assignments'][2]['review_reasons']);
    $suite->same(['Missing account','Missing number','No matching membership'], $result['assignments'][3]['review_reasons']);

    $review = $directory->inspect(null,null,'','review');
    $suite->same(2, count($review['memberships']));
    $suite->same(3, count($review['assignments']));
    foreach (array_merge($review['memberships'], $review['assignments']) as $row) $suite->true($row['review_reasons'] !== []);
    $suite->same(999, (int) $review['memberships'][1]['user_id']);
    $suite->same(999, (int) $review['assignments'][2]['user_id']);
    $suite->same(1, count($directory->inspect(null,null,'review-user','review')['memberships']));
    $suite->throws(static fn () => $directory->inspect(null,null,'','all OR 1=1'));

    $matched = $directory->inspect(null,null,'review-user');
    $suite->same(1, count($matched['memberships']));
    $suite->same(2, count($matched['assignments']));
    $matched = $directory->inspect(null,null,'ALICE@example.invalid');
    $suite->same(2, count($matched['memberships']));
    $suite->same(2, count($matched['assignments']));
    $matched = $directory->inspect(null,null,'15550003333');
    $suite->same(0, count($matched['memberships']));
    $suite->same(1, count($matched['assignments']));
    $suite->same(0, count($directory->inspect(null,null,'%')['assignments']));
    $suite->same(0, count($directory->inspect(null,null,"' OR 1=1 --")['assignments']));
    foreach ([str_repeat('x',129), "bad\x00value", "\xff"] as $invalid) {
        $suite->throws(static fn () => $directory->inspect(null,null,$invalid));
    }
    $pdo->beginTransaction();
    $directory->inspect();
    $suite->true($pdo->inTransaction());
    $pdo->rollBack();
    $saved = $_SESSION ?? [];
    try {
        $_SESSION = ['user_id'=>1,'auth_version'=>1,'last_activity'=>time()];
        $view = new View(dirname(__DIR__) . '/app/views');
        $controller = new UserAdminController($pdo,new Auth($pdo,new Csrf()),new PasswordHasher(),$view,'Test');
        $request = new Request('GET','/admin/users',['tab'=>'shared-review'],[],[],'127.0.0.1','test');
        $response = $controller->index($request);
        $suite->same(200, $response->status);
        $suite->true(str_contains($response->body, 'Shared inbox access is not enabled'));
        $suite->true(str_contains($response->body, '&lt;review-user&gt;'));
        $suite->true(!str_contains($response->body, '<review-user>'));
        $suite->true(str_contains($response->body, 'Additional membership'));
        $suite->true(str_contains($response->body, 'Legacy-linked'));
        $suite->true(str_contains($response->body, 'inactive'));
        $suite->true(str_contains($response->body, 'Missing account #999'));
        $suite->true(str_contains($response->body, 'Missing identity #999'));
        $suite->true(str_contains($response->body, 'Missing number #999'));
        $suite->true(str_contains($response->body, 'Account not active; Number not active; No matching membership'));
        $suite->true(str_contains($response->body, 'Missing account; Missing identity; No matching legacy link'));
        $suite->true(str_contains($response->body, 'Identity unavailable'));
        $suite->true(str_contains($response->body, 'None of the listed conditions'));

        $suite->true(!str_contains($response->body, 'id="managed-users"'));
        $suite->true(!str_contains($response->body, 'id="sender-numbers"'));
        $searchRequest = new Request('GET','/admin/users', ['tab'=>'shared-review','review_search'=>'<review-user>'], [], [], '127.0.0.1','test');
        $filterResponse = $controller->index(new Request('GET','/admin/users', ['tab'=>'shared-review','review_filter'=>'review'], [], [], '127.0.0.1','test'));
        $suite->true(str_contains($filterResponse->body, 'value="review" selected'));
        $suite->true(str_contains($filterResponse->body, 'Missing account #999'));
        foreach ([['review'], 'review OR 1=1', ''] as $badFilter) {
            $suite->throws(static fn () => $controller->index(new Request('GET','/admin/users', ['tab'=>'shared-review','review_filter'=>$badFilter], [], [], '127.0.0.1','test')));
        }
        $searchResponse = $controller->index($searchRequest);
        $suite->true(str_contains($searchResponse->body, 'value="&lt;review-user&gt;"'));
        $suite->true(!str_contains($searchResponse->body, '<review-user>'));
        $suite->throws(static fn () => $controller->index(new Request('GET','/admin/users', ['tab'=>'shared-review','review_search'=>['x']], [], [], '127.0.0.1','test')));
        $paged = new Request('GET','/admin/users', ['tab'=>'shared-review','membership_after'=>'1:1','assignment_after'=>'1:1'], [], [], '127.0.0.1','test');
        $pagedResponse = $controller->index($paged);
        $suite->same(200, $pagedResponse->status);
        $suite->true(str_contains($pagedResponse->body, 'First memberships'));
        $suite->true(str_contains($pagedResponse->body, 'First assignments'));
        $suite->true(str_contains($pagedResponse->body, '&lt;review-user&gt;'));
        foreach (['not-a-cursor', ['1:1']] as $invalid) {
            $bad = new Request('GET','/admin/users', ['tab'=>'shared-review','membership_after'=>$invalid], [], [], '127.0.0.1','test');
            try {
                $controller->index($bad);
                throw new RuntimeException('Expected invalid cursor');
            } catch (HttpException $exception) {
                $suite->same('invalid_shared_review_cursor', $exception->publicCode);
            }
        }
        $suite->same(4, (int) $pdo->query('SELECT COUNT(*) FROM user_numbers')->fetchColumn());
        $pdo->exec('PRAGMA query_only=OFF');
        $pdo->exec("UPDATE users SET status='active' WHERE id=2");
        $_SESSION = ['user_id'=>2,'auth_version'=>1,'last_activity'=>time()];
        $nonAdmin = new UserAdminController($pdo,new Auth($pdo,new Csrf()),new PasswordHasher(),$view,'Test');
        $suite->throws(static fn () => $nonAdmin->index($request));
        $suite->throws(static fn () => $nonAdmin->index($paged));
        $suite->throws(static fn () => $nonAdmin->index(new Request('GET','/admin/users',['tab'=>'shared-review','review_filter'=>'review'],[],[],'127.0.0.1','test')));
    } finally { $_SESSION = $saved; }
});

$suite->run('shared access review independently pages stable keys and rejects malformed cursors', function () use ($suite): void {
    $pdo = phase4Database();
    $user = $pdo->prepare("INSERT INTO users (username,email,password_hash,role,status,created_at,updated_at)
        VALUES (:name,:email,'hash','user','active','now','now')");
    $membership = $pdo->prepare("INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (:id,1,'now','now')");
    $assignment = $pdo->prepare("INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (:id,1,'now')");
    for ($i=0; $i<200; $i++) {
        $user->execute([':name'=>'review-cap-'.$i,':email'=>'review-cap-'.$i.'@example.invalid']);
        $id = (int) $pdo->lastInsertId();
        $membership->execute([':id'=>$id]); $assignment->execute([':id'=>$id]);
    }
    $pdo->exec("INSERT INTO provider_identities (ns_user,ns_domain,created_at) VALUES ('bob','example.invalid','now');
        INSERT INTO provider_identity_memberships (user_id,identity_id,created_at,updated_at) VALUES (200,2,'now','now');
        INSERT INTO sms_numbers (ns_number,ns_domain,owner_ns_user,label,active,created_at,updated_at)
            VALUES ('15550003333','example.invalid','bob','Other',1,'now','now');
        INSERT INTO user_numbers (user_id,sms_number_id,assigned_at) VALUES (200,2,'now')");
    $directory = new \SmsApp\Administration\SharedAccessDirectory($pdo);
    $result = $directory->inspect();
    $suite->same(200, count($result['memberships']));
    $suite->same(200, count($result['assignments']));
    $suite->same('200:1', $result['memberships_next']);
    $suite->same('200:1', $result['assignments_next']);
    $suite->same(1, (int) $result['memberships'][0]['user_id']);
    $suite->same(200, (int) $result['memberships'][199]['user_id']);
    $nextMembers = $directory->inspect($result['memberships_next'],null);
    $suite->same(2, count($nextMembers['memberships']));
    $suite->same(200, (int) $nextMembers['memberships'][0]['user_id']);
    $suite->same(2, (int) $nextMembers['memberships'][0]['identity_id']);
    $suite->same(null, $nextMembers['memberships_next']);
    $suite->same(200, count($nextMembers['assignments']));
    $nextAssignments = $directory->inspect(null,$result['assignments_next']);
    $suite->same(2, count($nextAssignments['assignments']));
    $suite->same(200, (int) $nextAssignments['assignments'][0]['user_id']);
    $suite->same(2, (int) $nextAssignments['assignments'][0]['sms_number_id']);
    $suite->same(null, $nextAssignments['assignments_next']);
    $suite->same(200, count($nextAssignments['memberships']));
    $suite->same(200, count($directory->inspect('-1:-1', null)['memberships']));
    $filtered = $directory->inspect(null,null,'review-cap-');
    $suite->same(200, count($filtered['memberships']));
    $suite->true(is_string($filtered['memberships_next']));
    $suite->same(1, count($directory->inspect($filtered['memberships_next'],null,'REVIEW-CAP-')['memberships']));
    $suite->throws(static fn () => $directory->inspect($filtered['memberships_next'],null,'different'));
    $suite->throws(static fn () => $directory->inspect('200:1',null,'review-cap-'));
    $suite->throws(static fn () => $directory->inspect($filtered['memberships_next'],null,''));

    foreach (['abc','1:2 OR 1=1','1:','01:1','999999999999999999999:1', str_repeat('1',50)] as $invalid) {
        $suite->throws(static fn () => $directory->inspect($invalid,null));
    }
    $suite->same(false, $pdo->inTransaction());
    $activeTab = 'shared-review'; $sharedAccessReview = $result; $csrfToken = 'test';
    $reviewCursors = ['memberships'=>null,'assignments'=>null];
    ob_start(); require dirname(__DIR__) . '/app/views/admin-users.php'; $html = (string) ob_get_clean();
    $suite->true(str_contains($html, 'membership_after=200%3A1'));
    $suite->true(str_contains($html, 'assignment_after=200%3A1'));
    $sharedAccessReview = $directory->inspect('200:1','200:1');
    $reviewCursors = ['memberships'=>'200:1','assignments'=>'200:1'];
    ob_start(); require dirname(__DIR__) . '/app/views/admin-users.php'; $html = (string) ob_get_clean();
    $suite->true(str_contains($html, 'First memberships'));
    $suite->true(str_contains($html, 'First assignments'));
    $suite->true(str_contains($html, 'assignment_after=200%3A1#review-memberships'));
    $suite->true(str_contains($html, 'membership_after=200%3A1#review-assignments'));
    $sharedAccessReview = $filtered; $reviewCursors = []; $reviewSearch = 'review-cap-';
    ob_start(); require dirname(__DIR__) . '/app/views/admin-users.php'; $html = (string) ob_get_clean();
    $suite->true(str_contains($html, 'review_search=review-cap-'));
    $suite->true(str_contains($html, 'membership_after=200%3A2~'));
    $pdo->exec("UPDATE users SET status='disabled' WHERE id<>1");
    $review = $directory->inspect(null,null,'','review');
    $suite->same(200, count($review['memberships']));
    $suite->same(200, count($review['assignments']));
    $suite->true(is_string($review['memberships_next']));
    $suite->true(is_string($review['assignments_next']));
    $suite->same(1, count($directory->inspect($review['memberships_next'],null,'','review')['memberships']));
    $suite->same(1, count($directory->inspect(null,$review['assignments_next'],'','review')['assignments']));
    $suite->throws(static fn () => $directory->inspect($review['memberships_next'],null));
    $suite->throws(static fn () => $directory->inspect('200:1',null,'','review'));
    $suite->throws(static fn () => $directory->inspect($review['memberships_next'],null,'review-cap-','review'));
    $sharedAccessReview = $review; $reviewCursors = []; $reviewSearch = ''; $reviewFilter = 'review';
    ob_start(); require dirname(__DIR__) . '/app/views/admin-users.php'; $html = (string) ob_get_clean();
    $suite->true(str_contains($html, 'review_filter=review'));
    $suite->true(str_contains($html, 'value="review" selected'));


});

$suite->run('user management views separate accounts, creation, and sender actions', function () use ($suite): void {
    $render = static function (string $activeTab, int $reactivateNumberId = 0): string {
        $currentUser = ['id' => 1, 'timezone' => 'Asia/Manila'];
        $users = [['id' => 1, 'username' => '<Admin>', 'email' => 'admin@example.invalid', 'status' => 'active', 'role' => 'super_admin', 'ns_user' => '6001', 'ns_domain' => 'example.invalid']];
        $linkedUsers = $users;
        $smsNumbers = [['id' => 2, 'active' => 0, 'ns_number' => '2123527376', 'label' => 'Support <line>', 'owner_ns_user' => '6001', 'ns_domain' => 'example.invalid']];
        $userFormValues = ['timezone' => 'Asia/Manila'];
        $timezones = ['UTC', 'Asia/Manila'];
        $csrfToken = 'test';
        ob_start();
        require dirname(__DIR__) . '/app/views/admin-users.php';
        return (string) ob_get_clean();
    };
    $accounts = $render('users');
    $suite->true(str_contains($accounts, 'data-user-search'));
    $suite->true(str_contains($accounts, 'id="ns_timezone_1" name="timezone" maxlength="64" list="timezone-suggestions"'));
    $suite->true(str_contains($accounts, '<option value="Asia/Manila">'));

    $suite->true(str_contains($accounts, '&lt;Admin&gt;'));
    $suite->true(str_contains($accounts, '<details class="user-admin-account-card"'));
    $suite->true(str_contains($accounts, '/admin/users/1/password'));
    $suite->true(!str_contains($accounts, 'id="sender-numbers"'));
    $suite->true(!str_contains($accounts, 'id="create-user"'));
    $senders = $render('senders', 2);
    $suite->true(str_contains($senders, '+1 (212) 352-7376'));
    $suite->true(str_contains($senders, 'Support &lt;line&gt;'));
    $suite->true(!str_contains($senders, 'id="register-number"'));
    $registration = $render('register', 2);
    $suite->true(str_contains($registration, 'id="register-number"'));
    $suite->true(str_contains($registration, 'value="2123527376"'));
    $suite->true(str_contains($senders, 'Reactivate / assign'));
    $suite->true(!str_contains($senders, 'id="managed-users"'));
    $create = $render('create');
    $suite->true(str_contains($create, 'list="timezone-suggestions"'));
    $suite->true(str_contains($create, 'value="Asia/Manila"'));
    $suite->true(str_contains($create, 'data-password-feedback'));
    $suite->true(!str_contains($create, 'id="sender-numbers"'));
});

$suite->run('timezone suggestions are available across configuration, setup, and automation', function () use ($suite): void {
    $render = static function (string $view): string {
        $timezones = ['UTC', 'Asia/Manila', 'America/New_York'];
        $csrfToken = 'test';
        $configValues = ['timezone' => 'Asia/Manila'];
        $installerInput = ['timezone' => 'America/New_York'];
        $senders = [['ns_number' => '15551234567', 'label' => 'Test']];
        $activeView = 'automation';
        $preferences = ['timezone' => 'Asia/Manila'];
        $editingRule = ['id' => 1, 'timezone' => 'America/New_York'];
        ob_start();
        require dirname(__DIR__) . '/app/views/' . $view . '.php';
        return (string) ob_get_clean();
    };
    foreach (['admin-config', 'installer', 'outbound'] as $view) {
        $html = $render($view);
        $suite->true(str_contains($html, '<datalist id="timezone-suggestions">'));
        $suite->true(str_contains($html, '<option value="Asia/Manila">'));
        $suite->true(str_contains($html, 'list="timezone-suggestions"'));
    }
    $suite->true(str_contains($render('admin-config'), 'value="Asia/Manila"'));
    $suite->true(str_contains($render('installer'), 'value="America/New_York"'));
    $automation = $render('outbound');
    $suite->true(str_contains($automation, 'id="quiet_timezone" name="timezone" maxlength="64" list="timezone-suggestions" autocomplete="off" value="Asia/Manila"'));
    $suite->true(str_contains($automation, 'id="rule_timezone" name="timezone" maxlength="64" list="timezone-suggestions" autocomplete="off" value="America/New_York"'));
});

$suite->run('Phase 8 security headers are centralized, restrictive, and HTTPS-aware', function () use ($suite): void {
    $http = SecurityHeaders::values(false);
    $https = SecurityHeaders::values(true);
    $suite->same('nosniff', $http['X-Content-Type-Options'] ?? null);
    $suite->same('DENY', $http['X-Frame-Options'] ?? null);
    $suite->same('strict-origin-when-cross-origin', $http['Referrer-Policy'] ?? null);
    $suite->same('no-store, private', $http['Cache-Control'] ?? null);
    $suite->same(null, $http['Strict-Transport-Security'] ?? null);
    $suite->same('max-age=31536000', $https['Strict-Transport-Security'] ?? null);
    $suite->same('same-origin', $https['Cross-Origin-Opener-Policy'] ?? null);
    $suite->same('same-origin', $https['Cross-Origin-Resource-Policy'] ?? null);
    $suite->same('none', $https['X-Permitted-Cross-Domain-Policies'] ?? null);
    $suite->true(!str_contains($http['Content-Security-Policy'] ?? '', "'unsafe-inline'"));
    $apacheRules = file_get_contents(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . '.htaccess');
    $suite->true(is_string($apacheRules) && str_contains($apacheRules, 'Cross-Origin-Opener-Policy'));
    $suite->true(is_string($apacheRules) && str_contains($apacheRules, 'Strict-Transport-Security'));
});

$suite->finish();
