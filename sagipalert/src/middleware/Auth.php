<?php

namespace SagipAlert\Middleware;

use SagipAlert\Core\Csrf;
use SagipAlert\Core\Response;

final class Auth
{
    public static function currentUser(): ?array
    {
        return $_SESSION['user'] ?? null;
    }

    public static function requireLogin(): array
    {
        $user = self::currentUser();
        if ($user === null || empty($user['is_active'])) {
            Response::json(['error' => 'Authentication required'], 401);
        }
        return $user;
    }

    public static function requireRole(array|string $roles): array
    {
        $user = self::requireLogin();
        $allowed = is_array($roles) ? $roles : [$roles];
        if (!in_array($user['role'], $allowed, true)) {
            Response::json(['error' => 'You are not authorized for this action'], 403);
        }
        return $user;
    }

    public static function requireCsrf(): void
    {
        $submitted = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
        if ($submitted === null) {
            $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
            if (str_contains($contentType, 'application/json')) {
                $body = json_decode((string) file_get_contents('php://input'), true);
                $submitted = is_array($body) ? ($body['_csrf'] ?? null) : null;
            } else {
                $submitted = $_POST['_csrf'] ?? null;
            }
        }

        if (!Csrf::verify(is_string($submitted) ? $submitted : null)) {
            Response::json(['error' => 'Invalid or expired CSRF token'], 419);
        }
    }
}
