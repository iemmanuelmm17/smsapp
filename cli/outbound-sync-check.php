<?php
declare(strict_types=1);

use SmsApp\Support\Paths;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
if ($argc !== 1) {
    fwrite(STDERR, "Usage: php cli/outbound-sync-check.php\n");
    exit(2);
}
require dirname(__DIR__) . '/app/Support/Paths.php';
$path = Paths::path('data', 'app.sqlite');
if (!is_file($path) || !is_readable($path)) {
    fwrite(STDERR, "Application database not found or not readable.\n");
    exit(2);
}
try {
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA query_only = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $rows = $pdo->query(
        "SELECT s.status,
            CASE WHEN s.provider_message_id IS NOT NULL AND length(s.provider_message_id) > 0 THEN 1 ELSE 0 END AS provider_id,
            CASE WHEN s.initiated_by_username IS NOT NULL AND length(s.initiated_by_username) > 0 THEN 1 ELSE 0 END AS sender_snapshot,
            CASE WHEN s.session_id IS NOT NULL AND length(s.session_id) > 0 THEN 1 ELSE 0 END AS reply_session,
            (SELECT COUNT(*) FROM messages m WHERE m.owner_user_id = s.owner_user_id AND m.ns_message_id = s.provider_message_id) AS cached_matches,
            (SELECT COUNT(*) FROM messages m WHERE m.owner_user_id = s.owner_user_id AND m.ns_message_id = s.provider_message_id AND m.direction = 'outbound') AS outbound_matches,
            (SELECT COUNT(*) FROM messages m WHERE m.owner_user_id = s.owner_user_id AND m.ns_message_id = s.provider_message_id AND m.session_id = s.session_id) AS session_matches
         FROM scheduled_messages s ORDER BY s.id DESC LIMIT 5"
    )->fetchAll(PDO::FETCH_ASSOC);
    echo "Recent outbound sync check (newest first; no message content, identifiers, or phone numbers):\n";
    foreach ($rows as $index => $row) {
        printf("%d. status=%s provider_id=%d sender_snapshot=%d reply_session=%d cached_matches=%d outbound_matches=%d session_matches=%d\n",
            $index + 1, $row['status'], $row['provider_id'], $row['sender_snapshot'], $row['reply_session'],
            $row['cached_matches'], $row['outbound_matches'], $row['session_matches']);
    }
    if ($rows === []) echo "No outbound jobs found.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Check failed. Confirm migration 015 is applied and the database is accessible. No changes were made.\n");
    exit(2);
}
