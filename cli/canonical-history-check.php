<?php
declare(strict_types=1);

use SmsApp\Messaging\CanonicalHistoryInventory;
use SmsApp\Support\Paths;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
if ($argc !== 1) {
    fwrite(STDERR, "Usage: php cli/canonical-history-check.php\n");
    exit(2);
}
require dirname(__DIR__) . '/app/Support/Paths.php';
require dirname(__DIR__) . '/app/Support/HttpException.php';
require dirname(__DIR__) . '/app/Messaging/PhoneNumber.php';
require dirname(__DIR__) . '/app/Messaging/CanonicalHistoryResolver.php';
require dirname(__DIR__) . '/app/Messaging/CanonicalHistoryInventory.php';

$path = Paths::path('data', 'app.sqlite');
if (!is_file($path) || !is_readable($path)) {
    fwrite(STDERR, "Application database not found or not readable.\n");
    exit(2);
}
try {
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA query_only = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->beginTransaction();
    $result = (new CanonicalHistoryInventory($pdo))->inspect();
    $pdo->commit();
    echo "Canonical history inventory (aggregate counts only; sharing remains disabled):\n";
    foreach ($result as $name => $count) {
        echo $name . ': ' . $count . PHP_EOL;
    }
    $unresolved = $result['session_rows'] - $result['resolved'];
    echo "Unresolved session rows: $unresolved. This inventory is not a migration or an authorization check.\n";
    echo "No data was changed; even zero unresolved rows does not mean sharing is ready.\n";
    exit($unresolved === 0 ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, "Inventory failed. Confirm migration 016 is applied and the database is accessible. No data was changed.\n");
    exit(2);
}
