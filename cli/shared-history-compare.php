<?php
declare(strict_types=1);

use SmsApp\Messaging\SharedHistoryComparison;
use SmsApp\Support\Paths;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
if ($argc !== 1) { fwrite(STDERR, "Usage: php cli/shared-history-compare.php\n"); exit(2); }
require dirname(__DIR__) . '/app/Support/Paths.php';
require dirname(__DIR__) . '/app/Support/HttpException.php';
require dirname(__DIR__) . '/app/Messaging/PhoneNumber.php';
require dirname(__DIR__) . '/app/Messaging/CanonicalHistoryResolver.php';
require dirname(__DIR__) . '/app/Messaging/SharedHistoryComparison.php';
$path = Paths::path('data', 'app.sqlite');
if (!is_file($path) || !is_readable($path)) { fwrite(STDERR, "Application database not found or not readable.\n"); exit(2); }
try {
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA query_only=ON'); $pdo->exec('PRAGMA busy_timeout=5000'); $pdo->beginTransaction();
    $result = (new SharedHistoryComparison($pdo))->inspect();
    $pdo->commit();
    echo "Shared history database comparison (counts only; sharing remains disabled):\n";
    foreach ($result as $name=>$count) echo $name . ': ' . $count . PHP_EOL;
    $summary = ['source_sessions','shared_sessions','source_messages','shared_messages','source_notifications','archived_notifications','referenced_media','archived_media','source_media_links','archived_media_links','source_media_import_attempts','archived_media_import_attempts','source_automation_events','archived_automation_events','source_scheduled_jobs','archived_scheduled_jobs'];
    $issues = array_sum(array_diff_key($result, array_flip($summary)));
    echo "No rows or files changed. This does not verify private files, authorization, live sync or cutover safety.\n";
    exit($issues === 0 ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, "Comparison failed. Confirm migration 023 and database accessibility; no changes were made.\n");
    exit(2);
}
