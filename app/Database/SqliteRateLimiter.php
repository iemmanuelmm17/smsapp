<?php
declare(strict_types=1);

namespace SmsApp\Database;

use PDO;
use RuntimeException;
use Throwable;

final class SqliteRateLimiter implements \SmsApp\NetSapiens\RateLimiterInterface
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function waitForSlot(int $requestsPerMinute): void
    {
        $rate = max(1, min(600, $requestsPerMinute));
        $spacing = (int) floor(60_000_000 / $rate);
        $slot = 0;
        try {
            $this->pdo->exec('BEGIN IMMEDIATE');
            $now = (int) floor(microtime(true) * 1_000_000);
            $select = $this->pdo->prepare('SELECT next_slot_us FROM api_rate_limits WHERE bucket = :bucket');
            $select->execute([':bucket' => 'netsapiens']);
            $existing = $select->fetchColumn();
            $slot = max($now, $existing === false ? $now : (int) $existing);
            $upsert = $this->pdo->prepare(
                'INSERT INTO api_rate_limits (bucket, next_slot_us, updated_at)
                 VALUES (:bucket, :next_slot_us, :updated_at)
                 ON CONFLICT(bucket) DO UPDATE SET next_slot_us = excluded.next_slot_us, updated_at = excluded.updated_at'
            );
            $upsert->execute([
                ':bucket' => 'netsapiens',
                ':next_slot_us' => $slot + $spacing,
                ':updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ]);
            $this->pdo->exec('COMMIT');
        } catch (Throwable $exception) {
            try {
                $this->pdo->exec('ROLLBACK');
            } catch (Throwable) {
                // The transaction may already have ended.
            }
            throw new RuntimeException('The outbound API rate limiter could not reserve a request slot.', 0, $exception);
        }

        $delay = $slot - (int) floor(microtime(true) * 1_000_000);
        if ($delay > 0) {
            usleep(min($delay, 60_000_000));
        }
    }
}
