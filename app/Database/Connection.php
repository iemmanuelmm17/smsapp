<?php
declare(strict_types=1);

namespace SmsApp\Database;

use PDO;
use PDOException;
use RuntimeException;

final class Connection
{
    public static function open(string $databaseFile): PDO
    {
        $directory = dirname($databaseFile);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Private database storage could not be initialized.');
        }
        try {
            $pdo = new PDO('sqlite:' . $databaseFile, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ]);
            $pdo->exec('PRAGMA foreign_keys = ON');
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec('PRAGMA synchronous = NORMAL');
            $pdo->exec('PRAGMA secure_delete = ON');
            $pdo->exec('PRAGMA busy_timeout = 5000');
            @chmod($databaseFile, 0600);
            return $pdo;
        } catch (PDOException $exception) {
            throw new RuntimeException('The private database could not be opened.', 0, $exception);
        }
    }
}
