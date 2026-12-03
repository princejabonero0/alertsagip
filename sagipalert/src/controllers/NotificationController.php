<?php

namespace SagipAlert\Controllers;

use SagipAlert\Core\Database;
use SagipAlert\Core\Response;
use SagipAlert\Middleware\Auth;
use SagipAlert\Services\AuditLogger;

final class NotificationController
{
    public static function list(): void
    {
        $user = Auth::requireLogin();
        $database = Database::connection();
        $statement = $database->prepare(
            'SELECT id, incident_id, title, body, read_at, created_at
             FROM notifications WHERE user_id=? ORDER BY created_at DESC LIMIT 100'
        );
        $statement->execute([(int) $user['id']]);
        Response::json(['notifications' => $statement->fetchAll()]);
    }

    public static function markRead(array $parameters): void
    {
        $user = Auth::requireLogin();
        Auth::requireCsrf();
        $id = filter_var($parameters['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false) {
            Response::json(['error' => 'Invalid notification identifier'], 422);
        }
        $database = Database::connection();
        $database->prepare('UPDATE notifications SET read_at=now() WHERE id=? AND user_id=?')
            ->execute([(int) $id, (int) $user['id']]);
        Response::json(['ok' => true]);
    }
}
