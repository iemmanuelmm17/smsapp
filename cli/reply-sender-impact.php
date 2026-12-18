<?php
declare(strict_types=1);

use SmsApp\Messaging\ReplySenderImpact;
use SmsApp\Support\Paths;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
if ($argc !== 1) { fwrite(STDERR, "Usage: php cli/reply-sender-impact.php\n"); exit(2); }
require dirname(__DIR__) . '/app/Support/Paths.php';
require dirname(__DIR__) . '/app/Support/HttpException.php';
require dirname(__DIR__) . '/app/Messaging/PhoneNumber.php';
require dirname(__DIR__) . '/app/Messaging/ReplySenderImpact.php';
$path = Paths::path('data', 'app.sqlite');
if (!is_file($path) || !is_readable($path)) { fwrite(STDERR, "Application database not found or not readable.\n"); exit(2); }
try {
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA query_only=ON');
    $pdo->exec('PRAGMA busy_timeout=5000');
    $pdo->beginTransaction();
    $result = (new ReplySenderImpact($pdo))->inspect();
    $pdo->commit();
    echo "Reply sender impact (aggregate counts only; no send behavior changed):\n";
    foreach ($result as $name=>$count) echo $name . ': ' . $count . PHP_EOL;
    echo "Active means queued or claimed. Number comparison folds formatting and NANP 10/11-digit equivalents.\n";
    echo "Session data may have changed since the job was created; a match or mismatch does not prove provider semantics, delivery, or authorization.\n";
    echo "No messages were sent and no data was changed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Reply sender impact inspection failed. Confirm migrations and database accessibility; no changes were made.\n");
    exit(2);
}
