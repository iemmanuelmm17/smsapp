<?php
declare(strict_types=1);

$referenceId = bin2hex(random_bytes(8));
$status = (int) ($_SERVER['REDIRECT_STATUS'] ?? 500);
if (!in_array($status, [403, 404, 500], true)) {
    $status = 500;
}
try {
    require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    $referenceId = \SmsApp\Support\RequestContext::initialize();
    $logger = new \SmsApp\Support\Logger(\SmsApp\Support\Paths::path('logs', 'app.log'));
    $logger->info('apache_error_document', ['reference_id' => $referenceId, 'status' => $status]);
} catch (Throwable) {
    $root = dirname(__DIR__);
    $logFile = $root . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'app.log';
    @file_put_contents($logFile, json_encode([
        'timestamp' => gmdate('c'),
        'level' => 'INFO',
        'event' => 'apache_error_document',
        'reference_id' => $referenceId,
        'status' => $status,
    ], JSON_UNESCAPED_SLASHES) . PHP_EOL, FILE_APPEND | LOCK_EX);
}
header_remove('X-Powered-By');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
header("Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
header('Cache-Control: no-store, private');
http_response_code($status);
$message = $status === 403 ? 'You do not have permission to view this resource.' : ($status === 404 ? 'The requested page was not found.' : 'Something went wrong. Please try again later.');
echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Request error</title><body><main><h1>Request not completed</h1><p>'
    . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
    . '</p><p>Reference: ' . htmlspecialchars($referenceId, ENT_QUOTES, 'UTF-8') . '</p></main></body></html>';
