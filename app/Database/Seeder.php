<?php
declare(strict_types=1);

namespace SmsApp\Database;

use PDO;

final class Seeder
{
    public function seedFirstUser(PDO $pdo, int $userId): void
    {
        $folder = $pdo->prepare(
            'INSERT INTO folders (owner_user_id, parent_id, name, folder_key, is_system, created_at, updated_at)
             VALUES (:owner_user_id, NULL, :name, :folder_key, 1, :created_at, :updated_at)'
        );
        $now = gmdate('Y-m-d\TH:i:s\Z');
        foreach ([['Inbox', 'inbox'], ['Spam', 'spam'], ['Deleted', 'deleted']] as [$name, $key]) {
            $folder->execute([
                ':owner_user_id' => $userId,
                ':name' => $name,
                ':folder_key' => $key,
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
        }
    }
}
