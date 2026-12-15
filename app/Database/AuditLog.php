<?php
declare(strict_types=1);

namespace SmsApp\Database;

use PDO;

final class AuditLog
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function record(
        ?int $actorUserId,
        string $action,
        string $entityType,
        ?string $entityId,
        ?string $fieldName,
        string $ipAddress,
        string $userAgent
    ): void {
        $statement = $this->pdo->prepare(
            'INSERT INTO audit_log (actor_user_id, action, entity_type, entity_id, field_name, ip_hash, user_agent_hash, created_at)
             VALUES (:actor_user_id, :action, :entity_type, :entity_id, :field_name, :ip_hash, :user_agent_hash, :created_at)'
        );
        $statement->execute([
            ':actor_user_id' => $actorUserId,
            ':action' => substr($action, 0, 100),
            ':entity_type' => substr($entityType, 0, 60),
            ':entity_id' => $entityId === null ? null : substr($entityId, 0, 100),
            ':field_name' => $fieldName === null ? null : substr($fieldName, 0, 100),
            ':ip_hash' => $ipAddress === '' ? null : hash('sha256', $ipAddress),
            ':user_agent_hash' => $userAgent === '' ? null : hash('sha256', $userAgent),
            ':created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
    }
}
