<?php
declare(strict_types=1);

namespace SmsApp\Database;

use PDO;
use RuntimeException;
use Throwable;

final class Migrator
{
    public function migrate(PDO $pdo, string $directory): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
        $files = glob(rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '*.sql');
        if (!is_array($files)) {
            throw new RuntimeException('Database migrations could not be listed.');
        }
        sort($files, SORT_STRING);

        foreach ($files as $file) {
            $version = basename($file);
            $check = $pdo->prepare('SELECT 1 FROM schema_migrations WHERE version = :version');
            $check->execute([':version' => $version]);
            if ($check->fetchColumn() !== false) {
                continue;
            }
            $sql = file_get_contents($file);
            if (!is_string($sql) || trim($sql) === '') {
                throw new RuntimeException('A database migration is empty or unreadable.');
            }

            $pdo->beginTransaction();
            try {
                $pdo->exec($sql);
                $insert = $pdo->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (:version, :applied_at)');
                $insert->execute([':version' => $version, ':applied_at' => gmdate('Y-m-d\TH:i:s\Z')]);
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw new RuntimeException('A database migration could not be applied.', 0, $exception);
            }
        }
    }
}
