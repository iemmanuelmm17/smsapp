<?php
declare(strict_types=1);

use SmsApp\Messaging\SharedSyncReadiness;
use SmsApp\Support\Paths;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
if ($argc !== 1) { fwrite(STDERR, "Usage: php cli/shared-sync-check.php\n"); exit(2); }
require dirname(__DIR__) . '/app/Support/Paths.php';
require dirname(__DIR__) . '/app/Support/HttpException.php';
require dirname(__DIR__) . '/app/Messaging/PhoneNumber.php';
require dirname(__DIR__) . '/app/Messaging/SharedSyncReadiness.php';
$path = Paths::path('data', 'app.sqlite');
if (!is_file($path) || !is_readable($path)) { fwrite(STDERR, "Application database not found or not readable.\n"); exit(2); }
try {
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA query_only=ON'); $pdo->exec('PRAGMA busy_timeout=5000'); $pdo->beginTransaction();
    $result = (new SharedSyncReadiness($pdo))->inspect();
    $pdo->commit();
    echo "Legacy history vs. experimental shared SMS writer (aggregate counts; sharing disabled):\n";
    foreach ($result as $name=>$count) echo $name . ': ' . $count . PHP_EOL;
    $issues = array_sum(array_diff_key($result, array_flip(['source_sessions','source_messages'])));
    echo "Counts can overlap. Ties include all valid same-second messages in a session, not only latest messages.\n";
    echo "No rows or files changed. Valid timestamps do not prove provider ordering or readiness for live sync.\n";
    exit($issues === 0 ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, "Sync preflight failed. Check database accessibility and migrations; no changes were made.\n");
    exit(2);
}
