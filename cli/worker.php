<?php
declare(strict_types=1);

use SmsApp\Config\SettingsRepository;
use SmsApp\Database\Connection;
use SmsApp\Database\Migrator;
use SmsApp\Database\SqliteRateLimiter;
use SmsApp\Database\SqliteTokenCache;
use SmsApp\Messaging\MediaStorage;
use SmsApp\Messaging\OutboundWorker;
use SmsApp\NetSapiens\NetSapiensClient;
use SmsApp\NetSapiens\Transport\CurlHttpTransport;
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
    $maximum = 50;
    foreach (array_slice($argv, 1) as $argument) {
        if (preg_match('/^--max=(\d{1,3})$/D', $argument, $matches) === 1) {
            $maximum = max(1, min(250, (int) $matches[1]));
        } elseif ($argument !== '--once') {
            fwrite(STDERR, "Usage: php cli/worker.php [--once] [--max=1..250]\n");
            exit(2);
        }
    }

    $crypto = Crypto::load(Paths::path('config', 'master.key'));
    $settings = new SettingsRepository(Paths::path('config', 'settings.enc'), $crypto);
    $pdo = Connection::open(Paths::path('data', 'app.sqlite'));
    (new Migrator())->migrate($pdo, Paths::path('database', 'migrations'));
    $provider = new NetSapiensClient(
        $settings,
        new CurlHttpTransport(),
        new SqliteTokenCache($pdo, $crypto),
        new SqliteRateLimiter($pdo),
        $logger
    );
    $result = (new OutboundWorker($pdo, $provider, new MediaStorage($pdo)))->run($maximum);
    $logger->info('outbound_worker_cycle_complete', [
        'scheduled' => $result['scheduled'],
        'campaign_recipients' => $result['campaign_recipients'],
        'sent' => $result['sent'],
        'retried' => $result['retried'],
        'deferred' => $result['deferred'],
        'failed' => $result['failed'],
        'uncertain' => $result['uncertain'],
    ]);
    printf(
        "Outbound worker cycle complete: scheduled=%d, campaign_recipients=%d, sent=%d, retried=%d, deferred=%d, failed=%d, uncertain=%d\n",
        $result['scheduled'],
        $result['campaign_recipients'],
        $result['sent'],
        $result['retried'],
        $result['deferred'],
        $result['failed'],
        $result['uncertain']
    );
} catch (Throwable $exception) {
    $logger->error('outbound_worker_cycle_failed', [
        'exception' => get_class($exception),
    ]);
    fwrite(STDERR, "Outbound worker failed. Review the private application log using the timestamp of this run.\n");
    exit(1);
}
