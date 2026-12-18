<?php
declare(strict_types=1);

use SmsApp\Messaging\SharedMediaReadiness;
use SmsApp\Support\Paths;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
if ($argc !== 1) { fwrite(STDERR, "Usage: php cli/shared-media-check.php\n"); exit(2); }
require dirname(__DIR__) . '/app/Support/Paths.php';
require dirname(__DIR__) . '/app/Messaging/SharedMediaReadiness.php';
$path = Paths::path('data', 'app.sqlite');
if (!is_file($path) || !is_readable($path)) { fwrite(STDERR, "Application database not found or not readable.\n"); exit(2); }
try {
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA query_only=ON');
    $pdo->exec('PRAGMA busy_timeout=5000');
    $pdo->beginTransaction();
    $result = (new SharedMediaReadiness($pdo, Paths::root()))->inspect();
    $pdo->commit();
    echo "Shared media preflight (aggregate counts only; sharing remains disabled):\n";
    foreach ($result as $name => $count) echo $name . ': ' . $count . PHP_EOL;
    $issues = array_sum(array_diff_key($result, array_flip(['media_rows','referenced_media','unlinked_media'])));
    echo "No files or database rows were changed. A zero count is not proof of migration readiness; files may change during or after the check.\n";
    exit($issues === 0 ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, "Media preflight failed. Check database accessibility and migration 011. No files or rows were changed.\n");
    exit(2);
}
