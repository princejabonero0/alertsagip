<?php

namespace SagipAlert\Services;

use SagipAlert\Core\Database;

final class AuditLogger
{
    public static function log(string $action, string $entity = '', string $entityId = '', array $detail = []): void
    {
        $database = Database::connection();
        $statement = $database->prepare(
            'INSERT INTO audit_logs (user_id, actor_role, action, entity, entity_id, ip, detail)
             VALUES (?, ?, ?, NULLIF(?, \'\'), NULLIF(?, \'\'), ?, ?::jsonb)'
        );
        $statement->execute([
            $_SESSION['user']['id'] ?? null,
            $_SESSION['user']['role'] ?? null,
            $action,
            $entity,
            $entityId,
            $_SERVER['REMOTE_ADDR'] ?? null,
            json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }
}
