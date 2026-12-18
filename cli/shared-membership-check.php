<?php
declare(strict_types=1);

use SmsApp\Administration\SharedMembershipReadiness;
use SmsApp\Support\Paths;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
if ($argc !== 1) { fwrite(STDERR, "Usage: php cli/shared-membership-check.php\n"); exit(2); }
require dirname(__DIR__) . '/app/Support/Paths.php';
require dirname(__DIR__) . '/app/Administration/SharedMembershipReadiness.php';
$path = Paths::path('data', 'app.sqlite');
if (!is_file($path) || !is_readable($path)) { fwrite(STDERR, "Application database not found or not readable.\n"); exit(2); }
try {
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA query_only=ON'); $pdo->exec('PRAGMA busy_timeout=5000'); $pdo->beginTransaction();
    $result = (new SharedMembershipReadiness($pdo))->inspect();
    $pdo->commit();
    echo "Shared membership diagnostics (aggregate counts only; sharing remains disabled):\n";
    foreach ($result as $name=>$count) echo $name . ': ' . $count . PHP_EOL;
    $issueNames = ['legacy_links_missing_exact_membership','memberships_missing_user_or_identity',
        'assignments_missing_user_or_number','assignments_without_exact_membership'];
    $issues = array_sum(array_intersect_key($result, array_flip($issueNames)));
    echo "Counts can overlap. Secondary memberships and assignment blockers are diagnostic, not automatic changes.\n";
    echo "Read-only database inspection; empty counts are not proof of identity, authorization, provider approval or cutover readiness.\n";
    exit($issues === 0 ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, "Membership diagnostic failed. Confirm migrations and database accessibility; no changes were made.\n");
    exit(2);
}
