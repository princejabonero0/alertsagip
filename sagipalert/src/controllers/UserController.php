<?php

namespace SagipAlert\Controllers;

use SagipAlert\Core\Database;
use SagipAlert\Core\Response;
use SagipAlert\Core\Security;
use SagipAlert\Core\Validator;
use SagipAlert\Middleware\Auth;
use SagipAlert\Services\AuditLogger;

final class UserController
{
    public static function profile(): void
    {
        $user = Auth::requireLogin();
        $database = Database::connection();
        $statement = $database->prepare(
            'SELECT id, role, full_name, email, phone, language, is_active, last_login, created_at
             FROM users WHERE id = ?'
        );
        $statement->execute([(int) $user['id']]);
        $profile = $statement->fetch();
        if (!$profile) {
            Response::json(['error' => 'Profile not found'], 404);
        }
        Response::json(['user' => $profile]);
    }

    public static function updateProfile(): void
    {
        $user = Auth::requireLogin();
        Auth::requireCsrf();
        $body = json_decode((string) file_get_contents('php://input'), true);
        $body = is_array($body) ? $body : $_POST;

        $name = Validator::requiredString($body['full_name'] ?? null, 150);
        $language = in_array($body['language'] ?? null, ['en', 'ceb'], true) ? $body['language'] : null;
        $phone = Validator::mobile($body['phone'] ?? null);

        if ($name === null || $language === null || $phone === null) {
            Response::json(['error' => 'A valid name, language, and mobile number are required'], 422);
        }

        $database = Database::connection();
        $statement = $database->prepare(
            'UPDATE users SET full_name = ?, phone = ?, phone_hash = ?, language = ?, updated_at = now() WHERE id = ?'
        );
        $statement->execute([$name, $phone, Security::phoneHash($phone), $language, (int) $user['id']]);

        $_SESSION['user']['full_name'] = $name;
        $_SESSION['user']['phone'] = $phone;
        $_SESSION['user']['language'] = $language;

        AuditLogger::log('profile.updated', 'user', (string) $user['id']);
        Response::json(['ok' => true, 'user' => $_SESSION['user']]);
    }

    public static function adminListUsers(): void
    {
        Auth::requireRole('admin');
        $database = Database::connection();
        $statement = $database->query(
            'SELECT u.id, u.role, u.full_name, u.email, u.phone, u.language, u.is_active,
                    u.failed_logins, u.last_login, u.created_at,
                    r.unit_id AS responder_unit_id, ru.name AS responder_unit_name
             FROM users u
             LEFT JOIN responders r ON r.user_id = u.id
             LEFT JOIN responder_units ru ON ru.id = r.unit_id
             ORDER BY u.created_at DESC'
        );
        Response::json(['users' => $statement->fetchAll()]);
    }

    public static function adminCreateUser(): void
    {
        Auth::requireRole('admin');
        Auth::requireCsrf();
        $body = json_decode((string) file_get_contents('php://input'), true);
        $body = is_array($body) ? $body : $_POST;

        $name = Validator::requiredString($body['full_name'] ?? null, 150);
        $email = filter_var($body['email'] ?? null, FILTER_VALIDATE_EMAIL);
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';
        $phone = Validator::mobile($body['phone'] ?? null);
        $role = in_array($body['role'] ?? null, ['resident', 'dispatcher', 'responder', 'admin'], true) ? $body['role'] : null;
        $language = in_array($body['language'] ?? 'en', ['en', 'ceb'], true) ? $body['language'] : 'en';

        if ($name === null || $email === false || $phone === null || strlen($password) < 12 || $role === null) {
            Response::json(['error' => 'Provide a valid name, email, mobile number, role, and password'], 422);
        }

        $database = Database::connection();
        $exists = $database->prepare('SELECT id FROM users WHERE lower(email) = lower(?)');
        $exists->execute([(string) $email]);
        if ($exists->fetchColumn()) {
            Response::json(['error' => 'Email is already registered'], 409);
        }

        $database->beginTransaction();
        try {
            $passwordHash = password_hash($password, PASSWORD_ARGON2ID);
            $insert = $database->prepare(
                'INSERT INTO users (role, full_name, email, phone, phone_hash, password_hash, language)
                 VALUES (?, ?, lower(?), ?, ?, ?, ?) RETURNING id'
            );
            $insert->execute([$role, $name, (string) $email, $phone, Security::phoneHash($phone), $passwordHash, $language]);
            $userId = (int) $insert->fetchColumn();

            if ($role === 'responder') {
                $unitId = filter_var($body['unit_id'] ?? null, FILTER_VALIDATE_INT);
                if ($unitId === false || (int) $unitId < 1) {
                    throw new \InvalidArgumentException('A responder unit is required');
                }
                $unit = $database->prepare('SELECT id FROM responder_units WHERE id = ? AND is_active = TRUE');
                $unit->execute([(int) $unitId]);
                if (!$unit->fetchColumn()) {
                    throw new \InvalidArgumentException('Responder unit is invalid or inactive');
                }

                $badge = Validator::requiredString($body['badge_label'] ?? null, 50) ?? ('SA-' . $userId);
                $database->prepare('INSERT INTO responders (user_id, unit_id, badge_label) VALUES (?, ?, ?)')
                    ->execute([$userId, (int) $unitId, $badge]);
                $database->prepare(
                    'INSERT INTO responder_status (responder_id, status) SELECT id, \'inactive\' FROM responders WHERE user_id = ?'
                )->execute([$userId]);
            }

            $database->commit();
        } catch (\InvalidArgumentException $exception) {
            $database->rollBack();
            Response::json(['error' => $exception->getMessage()], 422);
        } catch (\Throwable $exception) {
            $database->rollBack();
            throw $exception;
        }

        AuditLogger::log('account.created', 'user', (string) $userId, ['role' => $role]);
        Response::json(['ok' => true, 'user_id' => $userId], 201);
    }

    public static function adminSetStatus(array $parameters): void
    {
        $admin = Auth::requireRole('admin');
        Auth::requireCsrf();
        $targetId = filter_var($parameters['id'] ?? null, FILTER_VALIDATE_INT);
        if ($targetId === false) {
            Response::json(['error' => 'Invalid user identifier'], 422);
        }

        $body = json_decode((string) file_get_contents('php://input'), true);
        $body = is_array($body) ? $body : $_POST;
        $isActive = filter_var($body['is_active'] ?? null, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
        $role = in_array($body['role'] ?? null, ['resident', 'dispatcher', 'responder', 'admin'], true) ? $body['role'] : null;

        if ($isActive === null && $role === null) {
            Response::json(['error' => 'Provide is_active or role'], 422);
        }
        if ((int) $targetId === (int) $admin['id'] && $isActive === false) {
            Response::json(['error' => 'You cannot deactivate your own administrator account'], 403);
        }

        $database = Database::connection();
        $statement = $database->prepare('UPDATE users SET is_active = COALESCE(?, is_active), role = COALESCE(?, role), updated_at = now() WHERE id = ?');
        $statement->execute([$isActive, $role, (int) $targetId]);

        AuditLogger::log('account.updated', 'user', (string) $targetId, ['is_active' => $isActive, 'role' => $role]);
        Response::json(['ok' => true]);
    }

    public static function adminListUnits(): void
    {
        Auth::requireRole('admin');
        $database = Database::connection();
        $units = $database->query(
            'SELECT ru.id, ru.name, ru.agency, ru.contact_number, ru.is_active,
                    b.name AS barangay_name,
                    COUNT(r.id) AS responder_count
             FROM responder_units ru
             LEFT JOIN barangays b ON b.id = ru.barangay_id
             LEFT JOIN responders r ON r.unit_id = ru.id
             GROUP BY ru.id, ru.name, ru.agency, ru.contact_number, ru.is_active, b.name
             ORDER BY ru.name'
        )->fetchAll();
        Response::json(['units' => $units]);
    }

    public static function adminCreateUnit(): void
    {
        Auth::requireRole('admin');
        Auth::requireCsrf();
        $body = json_decode((string) file_get_contents('php://input'), true);
        $body = is_array($body) ? $body : $_POST;

        $name = Validator::requiredString($body['name'] ?? null, 160);
        $agency = in_array($body['agency'] ?? null, ['MDRRMO', 'fire', 'police', 'health', 'barangay', 'other'], true) ? $body['agency'] : null;
        $contact = Validator::mobile($body['contact_number'] ?? null);
        $barangayId = filter_var($body['barangay_id'] ?? null, FILTER_VALIDATE_INT);

        if ($name === null || $agency === null || $contact === null) {
            Response::json(['error' => 'Provide a unit name, valid agency, and contact number'], 422);
        }

        $database = Database::connection();
        $database->beginTransaction();
        try {
            $statement = $database->prepare(
                'INSERT INTO responder_units (name, agency, barangay_id, contact_number)
                 VALUES (?, ?, NULLIF(?, 0), ?) RETURNING id'
            );
            $statement->execute([$name, $agency, $barangayId === false ? null : (int) $barangayId, $contact]);
            $unitId = (int) $statement->fetchColumn();
            $database->commit();
        } catch (\Throwable $exception) {
            $database->rollBack();
            throw $exception;
        }

        AuditLogger::log('responder_unit.created', 'responder_unit', (string) $unitId, ['name' => $name]);
        Response::json(['ok' => true, 'unit_id' => $unitId], 201);
    }
}
