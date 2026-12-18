<?php
declare(strict_types=1);

use SmsApp\Messaging\SharedWebhookEvidenceInventory;
use SmsApp\Support\Crypto;
use SmsApp\Support\Paths;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
if ($argc !== 1) { fwrite(STDERR, "Usage: php cli/shared-webhook-evidence.php\n"); exit(2); }
require dirname(__DIR__) . '/app/Support/Paths.php';
require dirname(__DIR__) . '/app/Support/Crypto.php';
require dirname(__DIR__) . '/app/Support/HttpException.php';
require dirname(__DIR__) . '/app/Messaging/PhoneNumber.php';
require dirname(__DIR__) . '/app/Messaging/SharedWebhookEvidenceInventory.php';
$database = Paths::path('data', 'app.sqlite');
$key = Paths::path('config', 'master.key');
if (!extension_loaded('sodium') || !is_file($database) || !is_readable($database) || !is_file($key) || !is_readable($key)) {
    fwrite(STDERR, "Cannot access the required local database, encryption key or sodium extension. No changes were made.\n"); exit(2);
}
try {
    $crypto = Crypto::load($key);
    $pdo = new PDO('sqlite:' . $database, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA query_only=ON'); $pdo->exec('PRAGMA busy_timeout=5000'); $pdo->beginTransaction();
    $result = (new SharedWebhookEvidenceInventory($pdo, [$crypto, 'decrypt']))->inspect();
    $pdo->commit();
    echo "Retained message webhook metadata (aggregate counts only; sharing remains disabled):\n";
    foreach ($result as $name=>$count) echo $name . ': ' . $count . PHP_EOL;
    echo "Reads and decrypts up to 10,000 most recent retained message events locally in memory; other events are not included.\n";
    echo "older_events_not_scanned is a yes/no flag. Failures and oversized payloads are excluded from field counts.\n";
    echo "Field groups include documented app aliases; nonempty does not mean a valid number, timestamp or status.\n";
    echo "Fallback and selected alias counts reflect current parser precedence; phone-like does not establish a real phone or sender identity.\n";
    echo "Dialed comparisons use the same owner and cached session local/remote numbers; they do not establish actual routing.\n";
    echo "Candidate key presence does not prove an update revision, monotonic ordering, timezone, historical coverage or readiness.\n";
    echo "No payloads, identifiers, secrets, or message content are printed. No files or rows were changed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Webhook evidence inspection failed. Confirm local database, key and migrations; no changes were made.\n");
    exit(2);
}
