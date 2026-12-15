<?php
declare(strict_types=1);

namespace SmsApp\Security;

use PDO;

final class LoginThrottle
{
    private const WINDOW_SECONDS = 900;
    private const MAX_FAILURES = 8;
    private const LOCK_SECONDS = 900;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function isLocked(string $ipAddress, string $username): bool
    {
        $key = $this->key($ipAddress, $username);
        $statement = $this->pdo->prepare('SELECT locked_until FROM login_attempts WHERE attempt_key = :attempt_key');
        $statement->execute([':attempt_key' => $key]);
        $lockedUntil = $statement->fetchColumn();
        return $lockedUntil !== false && (int) $lockedUntil > time();
    }

    public function recordFailure(string $ipAddress, string $username): void
    {
        $key = $this->key($ipAddress, $username);
        $now = time();
        $this->pdo->beginTransaction();
        try {
            $select = $this->pdo->prepare('SELECT window_started_at, failures FROM login_attempts WHERE attempt_key = :attempt_key');
            $select->execute([':attempt_key' => $key]);
            $row = $select->fetch();
            if (!is_array($row) || (int) $row['window_started_at'] <= $now - self::WINDOW_SECONDS) {
                $windowStarted = $now;
                $failures = 1;
            } else {
                $windowStarted = (int) $row['window_started_at'];
                $failures = (int) $row['failures'] + 1;
            }
            $lockedUntil = $failures >= self::MAX_FAILURES ? $now + self::LOCK_SECONDS : 0;
            $upsert = $this->pdo->prepare(
                'INSERT INTO login_attempts (attempt_key, window_started_at, failures, locked_until, updated_at)
                 VALUES (:attempt_key, :window_started_at, :failures, :locked_until, :updated_at)
                 ON CONFLICT(attempt_key) DO UPDATE SET window_started_at = excluded.window_started_at,
                     failures = excluded.failures, locked_until = excluded.locked_until, updated_at = excluded.updated_at'
            );
            $upsert->execute([
                ':attempt_key' => $key,
                ':window_started_at' => $windowStarted,
                ':failures' => $failures,
                ':locked_until' => $lockedUntil,
                ':updated_at' => $now,
            ]);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function clear(string $ipAddress, string $username): void
    {
        $statement = $this->pdo->prepare('DELETE FROM login_attempts WHERE attempt_key = :attempt_key');
        $statement->execute([':attempt_key' => $this->key($ipAddress, $username)]);
    }

    private function key(string $ipAddress, string $username): string
    {
        return hash('sha256', strtolower(trim($ipAddress)) . "\0" . strtolower(trim($username)));
    }
}
