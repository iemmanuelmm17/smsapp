<?php
declare(strict_types=1);

use SmsApp\Messaging\SharedAccessImpact;
use SmsApp\Support\Paths;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
if ($argc !== 1) { fwrite(STDERR, "Usage: php cli/shared-access-impact.php\n"); exit(2); }
require dirname(__DIR__) . '/app/Support/Paths.php';
require dirname(__DIR__) . '/app/Support/HttpException.php';
require dirname(__DIR__) . '/app/Messaging/PhoneNumber.php';
require dirname(__DIR__) . '/app/Messaging/SharedConversationAccess.php';
require dirname(__DIR__) . '/app/Messaging/SharedAccessImpact.php';
$path = Paths::path('data', 'app.sqlite');
if (!is_file($path) || !is_readable($path)) { fwrite(STDERR, "Application database not found or not readable.\n"); exit(2); }
try {
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA query_only=ON');
    $pdo->exec('PRAGMA busy_timeout=5000');
    $pdo->beginTransaction();
    $result = (new SharedAccessImpact($pdo))->inspect();
    $pdo->commit();
    echo "Legacy owner access impact (aggregate counts only; sharing remains disabled):\n";
    foreach ($result as $name => $count) echo $name . ': ' . $count . PHP_EOL;
    echo "Visible means not locally or remotely deleted, including spam and archived folders. Messages exclude deleted rows.\n";
    echo "Prototype checks compare each session's current owner, not prospective shared users; they do not check active number status.\n";
    echo "Counts are diagnostic, not proof of authorization, migration completeness, or cutover readiness. No changes were made.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Access impact inspection failed. Confirm migrations and database accessibility; no changes were made.\n");
    exit(2);
}
