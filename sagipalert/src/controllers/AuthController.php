<?php

namespace SagipAlert\Controllers;

use SagipAlert\Core\Database;
use SagipAlert\Core\Response;
use SagipAlert\Core\Security;
use SagipAlert\Core\Validator;
use SagipAlert\Middleware\Auth;
use SagipAlert\Services\AuditLogger;

final class AuthController
{
    public static function register(): void
    {
        Auth::requireCsrf();
        $body = self::jsonBody();

        $name = Validator::requiredString($body['full_name'] ?? null, 150);
        $email = filter_var($body['email'] ?? null, FILTER_VALIDATE_EMAIL);
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';
        $phone = Validator::mobile($body['phone'] ?? null);
        $language = in_array($body['language'] ?? 'en', ['en', 'ceb'], true) ? $body['language'] : 'en';

        if ($name === null || $email === false || $phone === null || strlen($password) < 12) {
            Response::json(['error' => 'Enter a valid name, email, mobile number, and password of at least 12 characters'], 422);
        }

        $database = Database::connection();
        $exists = $database->prepare('SELECT id FROM users WHERE lower(email) = lower(?)');
        $exists->execute([(string) $email]);
        if ($exists->fetchColumn()) {
            Response::json(['error' => 'An account already uses that email address'], 409);
        }

        $hash = password_hash($password, PASSWORD_ARGON2ID);
        if (!is_string($hash)) {
            Response::json(['error' => 'Unable to secure the password'], 500);
        }

        $statement = $database->prepare(
            'INSERT INTO users (role, full_name, email, phone, phone_hash, password_hash, language)
             VALUES (\'resident\', ?, lower(?), ?, ?, ?, ?) RETURNING id'
        );
        $statement->execute([$name, (string) $email, $phone, Security::phoneHash($phone), $hash, $language]);
        $id = (int) $statement->fetchColumn();

        AuditLogger::log('account.register', 'user', (string) $id, ['role' => 'resident']);

        self::startSession((int) $id, 'resident', $name, (string) $email, $phone, $language, true);
        Response::json(['ok' => true, 'message' => 'Resident account created'], 201);
    }

    public static function login(): void
    {
        Auth::requireCsrf();
        $body = self::jsonBody();
        $email = filter_var($body['email'] ?? null, FILTER_VALIDATE_EMAIL);
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';

        if ($email === false || $password === '') {
            Response::json(['error' => 'Email and password are required'], 422);
        }

        $database = Database::connection();
        $statement = $database->prepare(
            'SELECT id, role, full_name, email, phone, language, password_hash, is_active, failed_logins, locked_until
             FROM users WHERE lower(email) = lower(?)'
        );
        $statement->execute([(string) $email]);
        $user = $statement->fetch();

        if (!$user) {
            usleep(250000);
            Response::json(['error' => 'Invalid email or password'], 401);
        }

        if (!empty($user['locked_until']) && strtotime((string) $user['locked_until']) > time()) {
            Response::json(['error' => 'Account is temporarily locked. Try again later.'], 423);
        }

        if (!(bool) $user['is_active'] || !password_verify($password, (string) $user['password_hash'])) {
            $failed = ((int) $user['failed_logins']) + 1;
            $locked = $failed >= 5 ? "NOW() + INTERVAL '15 minutes'" : 'NULL';
            $update = $database->prepare("UPDATE users SET failed_logins = ?, locked_until = $locked, updated_at = now() WHERE id = ?");
            $update->execute([$failed, (int) $user['id']]);
            AuditLogger::log('login.failed', 'user', (string) $user['id']);
            usleep(250000);
            Response::json(['error' => 'Invalid email or password'], 401);
        }

        $database->prepare('UPDATE users SET failed_logins = 0, locked_until = NULL, last_login = now(), updated_at = now() WHERE id = ?')
            ->execute([(int) $user['id']]);

        session_regenerate_id(true);
        self::startSession(
            (int) $user['id'], (string) $user['role'], (string) $user['full_name'],
            (string) $user['email'], $user['phone'] ? (string) $user['phone'] : null,
            (string) $user['language'], true
        );

        AuditLogger::log('login.success', 'user', (string) $user['id']);
        Response::json(['ok' => true, 'user' => $_SESSION['user']]);
    }

    public static function me(): void
    {
        $user = Auth::requireLogin();
        Response::json(['user' => $user]);
    }

    public static function logout(): void
    {
        Auth::requireLogin();
        Auth::requireCsrf();
        AuditLogger::log('logout', 'user', (string) $_SESSION['user']['id']);
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
        Response::json(['ok' => true]);
    }

    public static function passwordResetRequest(): void
    {
        Auth::requireCsrf();
        $body = self::jsonBody();
        $email = filter_var($body['email'] ?? null, FILTER_VALIDATE_EMAIL);

        if ($email !== false) {
            $database = Database::connection();
            $statement = $database->prepare('SELECT id, is_active FROM users WHERE lower(email) = lower(?)');
            $statement->execute([(string) $email]);
            $user = $statement->fetch();

            if ($user && (bool) $user['is_active']) {
                [$rawToken, $tokenHash] = Security::passwordResetToken();
                $insert = $database->prepare(
                    'INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, NOW() + INTERVAL \'30 minutes\')'
                );
                $insert->execute([(int) $user['id'], $tokenHash]);
                AuditLogger::log('password.reset_requested', 'user', (string) $user['id']);

                if (env('APP_ENV', 'production') !== 'production') {
                    Response::json(['ok' => true, 'message' => 'If the account exists, reset instructions are prepared.', 'development_token' => $rawToken]);
                }
            }
        }

        Response::json(['ok' => true, 'message' => 'If the account exists, reset instructions are prepared.']);
    }

    public static function passwordResetConfirm(): void
    {
        Auth::requireCsrf();
        $body = self::jsonBody();
        $token = is_string($body['token'] ?? null) ? $body['token'] : '';
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';

        if ($token === '' || strlen($password) < 12) {
            Response::json(['error' => 'A reset token and password of at least 12 characters are required'], 422);
        }

        $database = Database::connection();
        $statement = $database->prepare(
            'SELECT id, user_id FROM password_resets
             WHERE token_hash = ? AND used_at IS NULL AND expires_at > now()
             ORDER BY id DESC LIMIT 1'
        );
        $statement->execute([Security::opaqueHash($token)]);
        $reset = $statement->fetch();

        if (!$reset) {
            Response::json(['error' => 'Reset token is invalid or expired'], 400);
        }

        $database->beginTransaction();
        try {
            $passwordHash = password_hash($password, PASSWORD_ARGON2ID);
            $database->prepare('UPDATE users SET password_hash = ?, failed_logins = 0, locked_until = NULL, updated_at = now() WHERE id = ?')
                ->execute([$passwordHash, (int) $reset['user_id']]);
            $database->prepare('UPDATE password_resets SET used_at = now() WHERE id = ?')->execute([(int) $reset['id']]);
            $database->prepare('UPDATE refresh_tokens SET revoked_at = now() WHERE user_id = ? AND revoked_at IS NULL')->execute([(int) $reset['user_id']]);
            $database->commit();
        } catch (\Throwable $exception) {
            $database->rollBack();
            throw $exception;
        }

        AuditLogger::log('password.reset_completed', 'user', (string) $reset['user_id']);
        Response::json(['ok' => true, 'message' => 'Password has been reset']);
    }

    private static function startSession(int $id, string $role, string $name, string $email, ?string $phone, string $language, bool $active): void
    {
        $_SESSION['user'] = [
            'id' => $id,
            'role' => $role,
            'full_name' => $name,
            'email' => $email,
            'phone' => $phone,
            'language' => $language,
            'is_active' => $active,
        ];
        $_SESSION['authenticated_at'] = time();
    }

    private static function jsonBody(): array
    {
        $body = json_decode((string) file_get_contents('php://input'), true);
        return is_array($body) ? $body : $_POST;
    }
}
