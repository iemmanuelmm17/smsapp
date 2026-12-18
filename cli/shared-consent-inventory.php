<?php
declare(strict_types=1);

use SmsApp\Messaging\SharedConsentInventory;
use SmsApp\Support\Paths;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
if ($argc !== 1) { fwrite(STDERR, "Usage: php cli/shared-consent-inventory.php\n"); exit(2); }
require dirname(__DIR__) . '/app/Support/Paths.php';
require dirname(__DIR__) . '/app/Support/HttpException.php';
require dirname(__DIR__) . '/app/Messaging/PhoneNumber.php';
require dirname(__DIR__) . '/app/Messaging/SharedConsentInventory.php';
$path = Paths::path('data', 'app.sqlite');
if (!is_file($path) || !is_readable($path)) { fwrite(STDERR, "Application database not found or not readable.\n"); exit(2); }
try {
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA query_only=ON');
    $pdo->exec('PRAGMA busy_timeout=5000');
    $pdo->beginTransaction();
    $counts = (new SharedConsentInventory($pdo))->inspect();
    $pdo->commit();
    echo "Legacy compliance inventory (aggregate counts only; sharing remains disabled):\n";
    foreach ($counts as $name => $value) echo $name . ': ' . $value . PHP_EOL;
    echo "Candidate pairs fold phone formatting and NANP 10/11-digit equivalents across ALL owners, not just shared members.\n";
    echo "A nonblock is only the legacy exact-pair check without an opt-out block; it is NOT consent or permission to send.\n";
    echo "Counts exclude unnormalizable records from pair comparisons and cannot establish identity, history, chronology or legal consent.\n";
    echo "No data was changed. Counts are not a migration or cutover decision.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Compliance inventory failed. Confirm migrations and database accessibility; no changes were made.\n");
    exit(2);
}
