<?php
declare(strict_types=1);

use SmsApp\Administration\SharedIdentityReadiness;
use SmsApp\Support\Paths;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
if ($argc !== 1) {
    fwrite(STDERR, "Usage: php cli/shared-identity-check.php\n");
    exit(2);
}
require dirname(__DIR__) . '/app/Support/Paths.php';
require dirname(__DIR__) . '/app/Administration/SharedIdentityReadiness.php';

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
    $result = (new SharedIdentityReadiness($pdo))->inspect();
    $pdo->commit();
    echo "Shared-identity foundation check (counts only; sharing remains disabled):\n";
    foreach ($result as $name => $count) {
        echo $name . ': ' . $count . PHP_EOL;
    }
    $issues = $result['missing_memberships'] + $result['extra_memberships'] + $result['mismatched_memberships'] + $result['assignments_without_matching_identity'];
    echo $issues === 0 ? "No identity or assignment inconsistencies found.\n" : "Review inconsistencies before proceeding; no changes were made.\n";
    exit($issues === 0 ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, "Check failed. Confirm migration 014 is applied and the database is accessible. No changes were made.\n");
    exit(2);
}
