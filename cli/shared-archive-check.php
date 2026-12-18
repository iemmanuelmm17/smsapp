<?php
declare(strict_types=1);

use SmsApp\Messaging\SharedArchiveReadiness;
use SmsApp\Support\Paths;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
if ($argc !== 1) { fwrite(STDERR, "Usage: php cli/shared-archive-check.php\n"); exit(2); }
require dirname(__DIR__) . '/app/Support/Paths.php';
require dirname(__DIR__) . '/app/Messaging/SharedArchiveReadiness.php';
$path = Paths::path('data', 'app.sqlite');
if (!is_file($path) || !is_readable($path)) { fwrite(STDERR, "Application database not found or not readable.\n"); exit(2); }
try {
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA query_only=ON');
    $pdo->exec('PRAGMA busy_timeout=5000');
    $pdo->beginTransaction();
    $result = (new SharedArchiveReadiness($pdo))->inspect();
    $pdo->commit();
    echo "Shared archive reader diagnostics (aggregate counts only; sharing remains disabled):\n";
    foreach ($result as $name => $count) echo $name . ': ' . $count . PHP_EOL;
    $issueNames = ['visible_oversized_conversation_timestamps', 'visible_nonstandard_folders',
        'visible_oversized_message_timestamps', 'visible_inbound_preview_over_bytes',
        'visible_snapshots_over_message_limit', 'visible_snapshots_over_byte_limit'];
    $issues = array_sum(array_intersect_key($result, array_flip($issueNames)));
    echo "Counts overlap. Missing/unparseable timestamp counts are diagnostics; SQLite parsing does not establish validity, timezone or provider ordering.\n";
    echo "An empty archive makes these checks vacuous. Hidden conversations and deleted messages are excluded from visible limits.\n";
    echo "Database reads only. Does not check staged files, access, export encoding or output size, live sync, concurrency or cutover safety.\n";
    exit($issues === 0 ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, "Archive preflight failed. Confirm migrations and database accessibility; no changes were made.\n");
    exit(2);
}
