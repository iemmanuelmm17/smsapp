<?php
declare(strict_types=1);

use SmsApp\Messaging\SharedQueuedWorkInventory;
use SmsApp\Support\Paths;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
if ($argc !== 1) { fwrite(STDERR, "Usage: php cli/shared-queued-work-inventory.php\n"); exit(2); }
require dirname(__DIR__) . '/app/Support/Paths.php';
require dirname(__DIR__) . '/app/Messaging/SharedQueuedWorkInventory.php';
$path = Paths::path('data', 'app.sqlite');
if (!is_file($path) || !is_readable($path)) { fwrite(STDERR, "Application database not found or not readable.\n"); exit(2); }
try {
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA query_only=ON'); $pdo->exec('PRAGMA busy_timeout=5000'); $pdo->beginTransaction();
    $result = (new SharedQueuedWorkInventory($pdo))->inspect();
    $pdo->commit();
    echo "Legacy queued work and prepared assignments (aggregate counts only; sharing disabled):\n";
    foreach ($result as $name=>$count) echo $name . ': ' . $count . PHP_EOL;
    echo "Scheduled counts are rows; campaign counts are recipient rows, split by parent campaign status.\n";
    echo "Exact assignment and prepared-active match are overlapping snapshots, not live authorization or send predictions.\n";
    echo "Orphan recipients are excluded from parent-based counts; missing-owner counts overlap other categories.\n";
    echo "Claimed or sending work may already be in flight; this does not cancel anything or predict revocation effects.\n";
    echo "No recipient, number, account or message values are printed. No changes were made.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Queued work inventory failed. Confirm database accessibility and migrations; no changes were made.\n");
    exit(2);
}
