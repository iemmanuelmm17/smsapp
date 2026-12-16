<?php
declare(strict_types=1);

use SmsApp\Database\Connection;
use SmsApp\Database\Migrator;
use SmsApp\Operations\MaintenanceService;
use SmsApp\Support\Logger;
use SmsApp\Support\Paths;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$apply = false;
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--apply' && !$apply) {
        $apply = true;
    } else {
        fwrite(STDERR, "Usage: php cli/maintenance.php [--apply]\nDefault mode is a dry run.\n");
        exit(2);
    }
}

$logger = new Logger(Paths::path('logs', 'app.log'));
try {
    $pdo = Connection::open(Paths::path('data', 'app.sqlite'));
    (new Migrator())->migrate($pdo, Paths::path('database', 'migrations'));
    $maintenance = new MaintenanceService($pdo);
    $counts = $apply ? $maintenance->apply() : $maintenance->preview();
    if ($apply) {
        $checkpoint = $pdo->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetch(PDO::FETCH_ASSOC);
        if (is_array($checkpoint) && (int) ($checkpoint['busy'] ?? 0) !== 0) {
            fwrite(STDERR, "Warning: SQLite could not fully checkpoint its WAL; rerun maintenance when no other app process is active.\n");
        }
    }
    $logger->info('maintenance_cycle_complete', ['applied' => $apply ? 1 : 0] + $counts);
    printf("Maintenance %s: aged webhook payloads=%d, expired consent records=%d, old login attempts=%d, old rate-limit rows=%d.\n",
        $apply ? 'applied' : 'dry-run',
        $counts['webhook_payloads'],
        $counts['expired_consent_records'],
        $counts['old_login_attempts'],
        $counts['old_rate_limit_rows']
    );
    if (!$apply) {
        echo "No records were deleted. Rerun with --apply only after reviewing the retention policy.\n";
    }
} catch (Throwable $exception) {
    $logger->error('maintenance_cycle_failed', ['exception' => get_class($exception)]);
    fwrite(STDERR, "Maintenance failed. Review the private application log using the time of this run.\n");
    exit(1);
}
