<?php

namespace SagipAlert\Controllers;

use SagipAlert\Core\Database;
use SagipAlert\Core\Response;
use SagipAlert\Middleware\Auth;
use SagipAlert\Services\AuditLogger;

final class RetentionController
{
    public static function list(): void
    {
        Auth::requireRole('admin');
        $database = Database::connection();
        $rows = $database->query('SELECT key, value_int, description, updated_at FROM retention_settings ORDER BY key')->fetchAll();
        Response::json(['settings' => $rows]);
    }

    public static function update(array $parameters): void
    {
        $admin = Auth::requireRole('admin');
        Auth::requireCsrf();
        $key = $parameters['key'] ?? '';
        $body = json_decode((string) file_get_contents('php://input'), true);
        $body = is_array($body) ? $body : $_POST;
        $value = filter_var($body['value'] ?? null, FILTER_VALIDATE_INT);

        if (!is_string($key) || $key === '' || $value === false || $value < 0) {
            Response::json(['error' => 'Valid setting key and non-negative value are required'], 422);
        }

        $database = Database::connection();
        $exists = $database->prepare('SELECT id FROM retention_settings WHERE key=?');
        $exists->execute([$key]);
        if (!$exists->fetch()) {
            Response::json(['error' => 'Unknown retention setting'], 404);
        }

        $database->prepare('UPDATE retention_settings SET value_int=?, updated_by=?, updated_at=now() WHERE key=?')
            ->execute([(int) $value, (int) $admin['id'], $key]);
        AuditLogger::log('retention_setting.updated', 'retention_setting', $key, ['value' => (int) $value]);
        Response::json(['ok' => true]);
    }
}
