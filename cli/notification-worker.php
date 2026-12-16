<?php
declare(strict_types=1);

use SmsApp\Config\SettingsRepository;
use SmsApp\Database\Connection;
use SmsApp\Database\Migrator;
use SmsApp\Messaging\ConversationExportService;
use SmsApp\Messaging\NativeSmtpTransport;
use SmsApp\Messaging\NotificationWorker;
use SmsApp\Support\Crypto;
use SmsApp\Support\Logger;
use SmsApp\Support\Paths;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$logger = new Logger(Paths::path('logs', 'app.log'));
try {
    $maximum = 20;
    foreach (array_slice($argv, 1) as $argument) {
        if (preg_match('/^--max=(\d{1,3})$/D', $argument, $matches) === 1) {
            $maximum = max(1, min(100, (int) $matches[1]));
        } elseif ($argument !== '--once') {
            fwrite(STDERR, "Usage: php cli/notification-worker.php [--once] [--max=1..100]\n");
            exit(2);
        }
    }

    $crypto = Crypto::load(Paths::path('config', 'master.key'));
    $settings = new SettingsRepository(Paths::path('config', 'settings.enc'), $crypto);
    $configuration = $settings->all();
    $pdo = Connection::open(Paths::path('data', 'app.sqlite'));
    (new Migrator())->migrate($pdo, Paths::path('database', 'migrations'));

    $smtp = $configuration['smtp'] ?? [];
    if (empty($smtp['enabled'])) {
        $logger->info('notification_worker_skipped', ['reason' => 'smtp_disabled']);
        echo "Notification worker skipped: SMTP notifications are disabled.\n";
        exit(0);
    }
    $host = (string) ($smtp['host'] ?? '');
    $fromEmail = (string) ($smtp['from_email'] ?? '');
    $publicUrl = (string) ($configuration['app']['public_url'] ?? '');
    if ($host === '' || filter_var($fromEmail, FILTER_VALIDATE_EMAIL) === false
        || !str_starts_with(strtolower($publicUrl), 'https://')) {
        throw new RuntimeException('SMTP notification configuration is incomplete.');
    }
    $smtpSettings = [
        'host' => $host,
        'port' => (int) ($smtp['port'] ?? 587),
        'encryption' => (string) ($smtp['encryption'] ?? 'starttls'),
        'username' => (string) ($smtp['username'] ?? ''),
        'password' => (string) ($smtp['password'] ?? ''),
        'timeout' => (int) ($smtp['timeout'] ?? 15),
        'from_email' => $fromEmail,
        'from_name' => (string) ($smtp['from_name'] ?? 'SMSApp'),
    ];
    $result = (new NotificationWorker(
        $pdo,
        new ConversationExportService($pdo),
        new NativeSmtpTransport(),
        $smtpSettings,
        rtrim($publicUrl, '/'),
        $logger
    ))->run($maximum);
    $logger->info('notification_worker_cycle_complete', $result);
    printf(
        "Notification worker cycle complete: claimed=%d, sent=%d, retried=%d, failed=%d, uncertain=%d, skipped=%d\n",
        $result['claimed'],
        $result['sent'],
        $result['retried'],
        $result['failed'],
        $result['uncertain'],
        $result['skipped']
    );
} catch (Throwable $exception) {
    $logger->error('notification_worker_cycle_failed', [
        'exception' => get_class($exception),
    ]);
    fwrite(STDERR, "Notification worker failed. Review the private application log using the timestamp of this run.\n");
    exit(1);
}
