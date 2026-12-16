<?php
declare(strict_types=1);

$referenceId = bin2hex(random_bytes(8));
try {
    require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    (new \SmsApp\Application())->run();
} catch (Throwable $exception) {
    $root = dirname(__DIR__);
    $logs = $root . DIRECTORY_SEPARATOR . 'logs';
    if (!is_dir($logs)) {
        @mkdir($logs, 0700, true);
    }
    $record = json_encode([
        'timestamp' => gmdate('c'),
        'level' => 'ERROR',
        'event' => 'bootstrap_failure',
        'reference_id' => $referenceId,
        'exception' => get_class($exception),
    ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if (is_string($record)) {
        @file_put_contents($logs . DIRECTORY_SEPARATOR . 'app.log', $record . PHP_EOL, FILE_APPEND | LOCK_EX);
    }
    header_remove('X-Powered-By');
    header('Content-Type: text/html; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
    header("Content-Security-Policy: default-src 'self'; base-uri 'self'; object-src 'none'; frame-ancestors 'none'; form-action 'self'; style-src 'self'; script-src 'self'");
    header('Cache-Control: no-store, private');
    http_response_code(500);
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Request error</title><h1>Request error</h1><p>Something went wrong. Please try again later.</p><p>Reference: ' . htmlspecialchars($referenceId, ENT_QUOTES, 'UTF-8') . '</p></html>';
}
