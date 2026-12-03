<?php

namespace SagipAlert\Controllers;

use SagipAlert\Core\Database;
use SagipAlert\Core\ImageCompressor;
use SagipAlert\Core\Response;
use SagipAlert\Core\Security;
use SagipAlert\Core\Validator;
use SagipAlert\Middleware\Auth;
use SagipAlert\Services\AuditLogger;
use SagipAlert\Services\SmsService;

final class ReportingController
{
    public static function barangays(): void
    {
        $database = Database::connection();
        $rows = $database->query('SELECT id, name, center_lat, center_lng FROM barangays ORDER BY name')->fetchAll();
        Response::json(['barangays' => $rows]);
    }

    public static function sendOtp(): void
    {
        Auth::requireCsrf();
        $body = self::jsonBody();
        $phone = Validator::mobile($body['phone'] ?? null);
        $deviceId = Validator::requiredString($body['device_id'] ?? null, 100);

        if ($phone === null || $deviceId === null) {
            Response::json(['error' => 'A valid mobile number and device identifier are required'], 422);
        }

        $database = Database::connection();
        $phoneHash = Security::phoneHash($phone);

        $blocked = $database->prepare('SELECT reason FROM blacklisted_numbers WHERE phone_hash = ? AND (expires_at IS NULL OR expires_at > now())');
        $blocked->execute([$phoneHash]);
        if ($blocked->fetch()) {
            Response::json(['error' => 'This mobile number is not permitted to submit reports'], 403);
        }

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $otpHash = hash_hmac('sha256', $otp, (string) env('APP_KEY', ''));
        $ttl = 300;

        $database->beginTransaction();
        try {
            $database->prepare(
                'INSERT INTO phone_verifications (phone_hash, device_id, otp_hash, attempts, expires_at)
                 VALUES (?, ?, ?, 0, NOW() + (? * INTERVAL \'1 second\'))'
            )->execute([$phoneHash, $deviceId, $otpHash, $ttl]);
            $database->commit();
        } catch (\Throwable $exception) {
            $database->rollBack();
            throw $exception;
        }

        SmsService::queueAndSend(null, null, $phone, 'otp_verification', 'en', 'SagipAlert OTP: ' . $otp . '. Valid for 5 minutes.');
        $response = ['ok' => true, 'message' => 'OTP sent'];
        if (env('APP_ENV', 'production') !== 'production') {
            $response['development_otp'] = $otp;
        }
        Response::json($response);
    }

    public static function verifyOtp(): void
    {
        Auth::requireCsrf();
        $body = self::jsonBody();
        $phone = Validator::mobile($body['phone'] ?? null);
        $deviceId = Validator::requiredString($body['device_id'] ?? null, 100);
        $otp = is_string($body['otp'] ?? null) ? preg_replace('/[^0-9]/', '', $body['otp']) : null;

        if ($phone === null || $deviceId === null || !is_string($otp) || strlen($otp) !== 6) {
            Response::json(['error' => 'Enter a valid phone number and 6-digit OTP'], 422);
        }

        $database = Database::connection();
        $phoneHash = Security::phoneHash($phone);
        $otpHash = hash_hmac('sha256', $otp, (string) env('APP_KEY', ''));

        $statement = $database->prepare(
            'SELECT id, otp_hash, attempts, expires_at FROM phone_verifications
             WHERE phone_hash = ? AND device_id = ? AND verified_at IS NULL
             ORDER BY id DESC LIMIT 1'
        );
        $statement->execute([$phoneHash, $deviceId]);
        $verification = $statement->fetch();

        if (!$verification) {
            Response::json(['error' => 'Verification code not found'], 400);
        }
        if (strtotime((string) $verification['expires_at']) <= time()) {
            Response::json(['error' => 'Verification code expired'], 400);
        }
        if ((int) $verification['attempts'] >= 5) {
            Response::json(['error' => 'Too many incorrect attempts'], 429);
        }

        if (!hash_equals((string) $verification['otp_hash'], $otpHash)) {
            $database->prepare('UPDATE phone_verifications SET attempts = attempts + 1 WHERE id = ?')
                ->execute([(int) $verification['id']]);
            Response::json(['error' => 'Incorrect verification code'], 400);
        }

        $database->beginTransaction();
        try {
            $database->prepare('UPDATE phone_verifications SET verified_at = now() WHERE id = ?')
                ->execute([(int) $verification['id']]);
            $database->prepare(
                'INSERT INTO verified_devices (device_id, phone_hash, verified_at)
                 VALUES (?, ?, now())
                 ON CONFLICT (device_id) DO UPDATE SET phone_hash = EXCLUDED.phone_hash, verified_at = now(), revoked = FALSE'
            )->execute([$deviceId, $phoneHash]);
            $database->commit();
        } catch (\Throwable $exception) {
            $database->rollBack();
            throw $exception;
        }

        AuditLogger::log('phone.otp_verified', 'phone_verification', (string) $verification['id']);
        Response::json(['ok' => true, 'verified' => true]);
    }

    public static function submit(): void
    {
        Auth::requireCsrf();
        $body = self::jsonBody();

        $type = in_array($body['type'] ?? null, ['vehicular', 'fire', 'medical', 'disaster', 'other'], true)
            ? $body['type'] : null;
        $description = Validator::requiredString($body['description'] ?? null, 4000);
        $phone = Validator::mobile($body['phone'] ?? null);
        $deviceId = Validator::requiredString($body['device_id'] ?? null, 100);
        $name = Validator::requiredString($body['reporter_name'] ?? null, 150);
        $locationSource = in_array($body['location_source'] ?? null, ['gps', 'pin', 'manual'], true)
            ? $body['location_source'] : null;
        $address = Validator::requiredString($body['address'] ?? null, 255);
        $barangayId = filter_var($body['barangay_id'] ?? null, FILTER_VALIDATE_INT);
        $lat = Validator::latitude($body['lat'] ?? null);
        $lng = Validator::longitude($body['lng'] ?? null);
        $panic = filter_var($body['is_panic'] ?? false, FILTER_VALIDATE_BOOL);
        $clientReportId = Validator::requiredString($body['client_report_id'] ?? null, 36);

        if ($type === null || $phone === null || $deviceId === null || $locationSource === null) {
            Response::json(['error' => 'Incident type, phone, device, and location source are required'], 422);
        }

        $database = Database::connection();
        $phoneHash = Security::phoneHash($phone);

        $verifiedDevice = $database->prepare('SELECT phone_hash FROM verified_devices WHERE device_id = ? AND phone_hash = ? AND revoked = FALSE');
        $verifiedDevice->execute([$deviceId, $phoneHash]);
        $phoneVerified = (bool) $verifiedDevice->fetchColumn();

        $user = Auth::currentUser();
        if ($user === null && !$phoneVerified) {
            Response::json(['error' => 'Verify the mobile number with OTP before submitting'], 403);
        }

        $blocked = $database->prepare('SELECT reason FROM blacklisted_numbers WHERE phone_hash = ? AND (expires_at IS NULL OR expires_at > now())');
        $blocked->execute([$phoneHash]);
        if ($blocked->fetch()) {
            Response::json(['error' => 'This mobile number is prohibited from submitting reports'], 403);
        }

        if ($lat === null || $lng === null) {
            if ($barangayId !== false) {
                $barangay = $database->prepare('SELECT center_lat, center_lng FROM barangays WHERE id = ?');
                $barangay->execute([(int) $barangayId]);
                $center = $barangay->fetch();
                if ($center) {
                    $lat = (float) $center['center_lat'];
                    $lng = (float) $center['center_lng'];
                }
            }
            if ($lat === null || $lng === null) {
                Response::json(['error' => 'A valid GPS location or barangay is required'], 422);
            }
        }

        if (is_string($clientReportId)) {
            $idempotent = $database->prepare('SELECT r.incident_id, i.code FROM reports r JOIN incidents i ON i.id=r.incident_id WHERE r.client_report_id = ?');
            $idempotent->execute([$clientReportId]);
            $existing = $idempotent->fetch();
            if ($existing) {
                $tracking = $database->prepare('SELECT token_hash FROM tracking_tokens tt JOIN reports r ON r.id=tt.report_id WHERE r.client_report_id = ? AND revoked=FALSE ORDER BY tt.id DESC LIMIT 1');
                $tracking->execute([$clientReportId]);
                $trackingHash = $tracking->fetchColumn();
                Response::json([
                    'ok' => true,
                    'already_submitted' => true,
                    'incident_code' => $existing['code'],
                ], 200);
            }
        }

        $hourCount = $database->prepare(
            'SELECT COUNT(*) FROM reports WHERE reporter_phone_hash = ? AND created_at > NOW() - INTERVAL \'1 hour\''
        );
        $hourCount->execute([$phoneHash]);
        $limit = 3;
        $setting = $database->prepare("SELECT value_int FROM retention_settings WHERE key = 'rate_reports_per_phone_hour'");
        $setting->execute();
        $configuredLimit = $setting->fetchColumn();
        if ($configuredLimit !== false) {
            $limit = (int) $configuredLimit;
        }
        if ((int) $hourCount->fetchColumn() >= $limit) {
            Response::json(['error' => 'Report submission limit reached. Please try again later.'], 429);
        }

        $radiusSetting = $database->prepare("SELECT value_int FROM retention_settings WHERE key = 'dup_radius_m'");
        $radiusSetting->execute();
        $radius = (int) ($radiusSetting->fetchColumn() ?: 150);
        $windowSetting = $database->prepare("SELECT value_int FROM retention_settings WHERE key = 'dup_window_min'");
        $windowSetting->execute();
        $window = (int) ($windowSetting->fetchColumn() ?: 30);

        $possibleDuplicate = null;
        $duplicateQuery = $database->prepare(
            'SELECT id, code, lat, lng, created_at,
                    (6371000 * acos(COS(RADIANS(?)) * COS(RADIANS(lat)) * COS(RADIANS(lng) - RADIANS(?)) + SIN(RADIANS(?)) * SIN(RADIANS(lat)))) AS distance_m
             FROM incidents
             WHERE type = ? AND primary_incident_id IS NULL
               AND created_at >= NOW() - (? * INTERVAL \'1 minute\')
               AND status NOT IN (\'resolved\',\'closed\',\'rejected\')
             ORDER BY distance_m ASC LIMIT 1'
        );
        $duplicateQuery->execute([$lat, $lng, $lat, $type, $window]);
        $candidate = $duplicateQuery->fetch();
        if ($candidate && (float) $candidate['distance_m'] <= $radius) {
            $possibleDuplicate = $candidate;
        }

        $database->beginTransaction();
        try {
            $incidentInsert = $database->prepare(
                'INSERT INTO incidents (type, description, status, lat, lng, location_precision, address_text, barangay_id, trust, occurred_at)
                 VALUES (?, ?, \'reported\', ?, ?, ?, ?, NULLIF(?, 0), \'unverified\', now()) RETURNING id, code'
            );
            $incidentInsert->execute([$type, $description, $lat, $lng, $locationSource === 'gps' ? 'exact' : 'approximate', $address, $barangayId === false ? null : (int) $barangayId]);
            $incident = $incidentInsert->fetch();
            $incidentId = (int) $incident['id'];
            $incidentCode = (string) $incident['code'];

            $reportInsert = $database->prepare(
                'INSERT INTO reports (incident_id, client_report_id, reporter_user_id, reporter_name, reporter_phone, reporter_phone_hash,
                                      phone_verified, device_id, is_panic, report_type, description, lat, lng, location_source,
                                      address_text, barangay_id, submitted_offline)
                 VALUES (?, NULLIF(?, \'\')::uuid, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULLIF(?, 0), FALSE)
                 RETURNING id'
            );
            $reportInsert->execute([
                $incidentId,
                $clientReportId,
                $user['id'] ?? null,
                $name,
                $phone,
                $phoneHash,
                $phoneVerified || $user !== null ? 'true' : 'false',
                $deviceId,
                $panic ? 'true' : 'false',
                $type,
                $description,
                $lat,
                $lng,
                $locationSource,
                $address,
                $barangayId === false ? null : (int) $barangayId,
            ]);
            $reportId = (int) $reportInsert->fetchColumn();

            if (!empty($_FILES['photo']) && (int) ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $photoDirectory = dirname(__DIR__, 2) . '/storage/uploads';
                if (!is_dir($photoDirectory)) {
                    mkdir($photoDirectory, 0700, true);
                }
                $destination = $photoDirectory . '/incident-' . $incidentId . '-report-' . $reportId;
                $photo = ImageCompressor::compress($_FILES['photo'], $destination);
                $database->prepare('UPDATE reports SET photo_path = ? WHERE id = ?')
                    ->execute([$photo['path'], $reportId]);
            }

            $rawTrackingToken = bin2hex(random_bytes(32));
            $trackingHash = Security::opaqueHash($rawTrackingToken);
            $database->prepare(
                'INSERT INTO tracking_tokens (report_id, token_hash, expires_at)
                 VALUES (?, ?, NOW() + INTERVAL \'30 days\')'
            )->execute([$reportId, $trackingHash]);

            $database->prepare(
                'INSERT INTO incident_status_history (incident_id, from_status, to_status, changed_by, note)
                 VALUES (?, NULL, \'reported\', ?, \'Report received\')'
            )->execute([$incidentId, $user['id'] ?? null]);

            if ($possibleDuplicate) {
                $database->prepare(
                    'INSERT INTO incident_links (incident_id, linked_incident_id, link_type, distance_m, minutes_apart)
                     VALUES (?, ?, \'possible_duplicate\', ?, ?)
                     ON CONFLICT (incident_id, linked_incident_id) DO NOTHING'
                )->execute([
                    $incidentId,
                    (int) $possibleDuplicate['id'],
                    (int) round((float) $possibleDuplicate['distance_m']),
                    max(0, (int) round((time() - strtotime((string) $possibleDuplicate['created_at'])) / 60)),
                ]);
            }

            $database->commit();
        } catch (\Throwable $exception) {
            $database->rollBack();
            throw $exception;
        }

        AuditLogger::log('incident.reported', 'incident', (string) $incidentId, [
            'type' => $type,
            'panic' => $panic,
            'possible_duplicate' => $possibleDuplicate !== null,
        ]);

        SmsService::queueAndSend($reportId, $incidentId, $phone, 'report_received', 'en',
            'SagipAlert received report ' . $incidentCode . '. Track: ' . self::trackingUrl($rawTrackingToken));

        Response::json([
            'ok' => true,
            'incident_code' => $incidentCode,
            'tracking_token' => $rawTrackingToken,
            'tracking_url' => self::trackingUrl($rawTrackingToken),
            'possible_duplicate' => $possibleDuplicate !== null,
        ], 201);
    }

    public static function tracking(array $parameters): void
    {
        $token = $parameters['token'] ?? '';
        if (!is_string($token) || strlen($token) < 32) {
            Response::json(['error' => 'Invalid tracking link'], 400);
        }

        $database = Database::connection();
        $statement = $database->prepare(
            'SELECT i.id, i.code, i.type, i.description, i.status, i.priority, i.severity,
                    i.lat, i.lng, i.address_text, i.created_at, i.resolved_at,
                    r.id AS report_id, r.reporter_name,
                    tt.expires_at, tt.revoked
             FROM tracking_tokens tt
             JOIN reports r ON r.id = tt.report_id
             JOIN incidents i ON i.id = r.incident_id
             WHERE tt.token_hash = ? AND tt.revoked = FALSE AND tt.expires_at > now()
             ORDER BY tt.id DESC LIMIT 1'
        );
        $statement->execute([Security::opaqueHash($token)]);
        $incident = $statement->fetch();
        if (!$incident) {
            Response::json(['error' => 'Tracking link is invalid or expired'], 404);
        }

        $history = $database->prepare('SELECT to_status, note, created_at FROM incident_status_history WHERE incident_id = ? ORDER BY created_at ASC');
        $history->execute([(int) $incident['id']]);

        $assignment = $database->prepare(
            'SELECT a.id, a.status, a.responded_at, a.en_route_at, a.on_scene_at,
                    ru.name AS unit_name, u.full_name AS responder_name,
                    rs.last_lat, rs.last_lng, rs.last_location_at
             FROM assignments a
             JOIN responder_units ru ON ru.id=a.unit_id
             JOIN responders r ON r.id=a.responder_id
             JOIN users u ON u.id=r.user_id
             LEFT JOIN responder_status rs ON rs.responder_id=r.id
             WHERE a.incident_id=? AND a.status IN (\'accepted\',\'en_route\',\'on_scene\')
             ORDER BY a.responded_at DESC NULLS LAST LIMIT 1'
        );
        $assignment->execute([(int) $incident['id']]);

        $location = null;
        if (in_array($incident['status'], ['accepted', 'en_route', 'on_scene'], true)) {
            $activeAssignment = $assignment->fetch();
            if ($activeAssignment) {
                $location = $activeAssignment;
            }
        }

        AuditLogger::log('tracking.viewed', 'incident', (string) $incident['id'], ['guest_tracking' => true]);
        Response::json([
            'incident' => $incident,
            'timeline' => $history->fetchAll(),
            'responder' => $location,
        ]);
    }

    public static function feedback(array $parameters): void
    {
        Auth::requireCsrf();
        $token = $parameters['token'] ?? '';
        $body = self::jsonBody();
        $rating = filter_var($body['rating'] ?? null, FILTER_VALIDATE_INT);
        $comment = Validator::requiredString($body['comment'] ?? '', 1000);

        if (!is_string($token) || !is_int($rating) || $rating < 1 || $rating > 5) {
            Response::json(['error' => 'Valid tracking token and rating from 1 to 5 are required'], 422);
        }

        $database = Database::connection();
        $statement = $database->prepare(
            'SELECT i.id, r.id AS report_id, i.status
             FROM tracking_tokens tt
             JOIN reports r ON r.id=tt.report_id
             JOIN incidents i ON i.id=r.incident_id
             WHERE tt.token_hash=? AND tt.revoked=FALSE AND tt.expires_at>now()'
        );
        $statement->execute([Security::opaqueHash($token)]);
        $record = $statement->fetch();
        if (!$record) {
            Response::json(['error' => 'Tracking link is invalid or expired'], 404);
        }
        if (!in_array($record['status'], ['resolved', 'closed'], true)) {
            Response::json(['error' => 'Feedback is available after resolution'], 409);
        }

        $insert = $database->prepare(
            'INSERT INTO feedback (incident_id, report_id, rating, comment)
             VALUES (?, ?, ?, ?) ON CONFLICT (report_id) DO UPDATE SET rating=EXCLUDED.rating, comment=EXCLUDED.comment, created_at=now()'
        );
        $insert->execute([(int) $record['id'], (int) $record['report_id'], $rating, $comment]);
        AuditLogger::log('feedback.submitted', 'incident', (string) $record['id'], ['rating' => $rating]);
        Response::json(['ok' => true]);
    }

    public static function residentHistory(): void
    {
        $user = Auth::requireRole('resident');
        $database = Database::connection();
        $statement = $database->prepare(
            'SELECT i.id, i.code, i.type, i.description, i.status, i.priority, i.severity,
                    i.lat, i.lng, i.address_text, i.created_at, i.resolved_at
             FROM reports r
             JOIN incidents i ON i.id=r.incident_id
             WHERE r.reporter_user_id=?
             ORDER BY r.created_at DESC'
        );
        $statement->execute([(int) $user['id']]);
        Response::json(['incidents' => $statement->fetchAll()]);
    }

    public static function adminBlacklist(): void
    {
        $admin = Auth::requireRole('admin');
        Auth::requireCsrf();
        $body = self::jsonBody();
        $phone = Validator::mobile($body['phone'] ?? null);
        $reason = Validator::requiredString($body['reason'] ?? null, 500);

        if ($phone === null || $reason === null) {
            Response::json(['error' => 'A valid mobile number and reason are required'], 422);
        }

        $expiresAt = null;
        $days = filter_var($body['expires_days'] ?? null, FILTER_VALIDATE_INT);
        $database = Database::connection();
        $phoneHash = Security::phoneHash($phone);

        $database->beginTransaction();
        try {
            if (is_int($days) && $days > 0) {
                $database->prepare(
                    'INSERT INTO blacklisted_numbers (phone_hash, reason, added_by, expires_at)
                     VALUES (?, ?, ?, NOW() + (? * INTERVAL \'1 day\'))
                     ON CONFLICT (phone_hash) DO UPDATE SET reason=EXCLUDED.reason, added_by=EXCLUDED.added_by,
                                                           expires_at=EXCLUDED.expires_at, created_at=now()'
                )->execute([$phoneHash, $reason, (int) $admin['id'], $days]);
            } else {
                $database->prepare(
                    'INSERT INTO blacklisted_numbers (phone_hash, reason, added_by, expires_at)
                     VALUES (?, ?, ?, NULL)
                     ON CONFLICT (phone_hash) DO UPDATE SET reason=EXCLUDED.reason, added_by=EXCLUDED.added_by,
                                                           expires_at=NULL, created_at=now()'
                )->execute([$phoneHash, $reason, (int) $admin['id']]);
            }
            $database->commit();
        } catch (\Throwable $exception) {
            $database->rollBack();
            throw $exception;
        }

        AuditLogger::log('number.blacklisted', 'blacklisted_number', $phoneHash, ['reason' => $reason]);
        Response::json(['ok' => true], 201);
    }

    public static function adminRemoveBlacklist(array $parameters): void
    {
        Auth::requireRole('admin');
        Auth::requireCsrf();
        $phone = Validator::mobile($parameters['phone'] ?? null);
        if ($phone === null) {
            Response::json(['error' => 'Invalid mobile number'], 422);
        }

        $database = Database::connection();
        $database->prepare('DELETE FROM blacklisted_numbers WHERE phone_hash = ?')
            ->execute([Security::phoneHash($phone)]);
        AuditLogger::log('number.blacklist_removed', 'phone', Security::phoneHash($phone));
        Response::json(['ok' => true]);
    }

    private static function trackingUrl(string $token): string
    {
        $base = rtrim((string) env('APP_URL', ''), '/');
        return ($base !== '' ? $base : '') . '/track/' . rawurlencode($token);
    }

    private static function jsonBody(): array
    {
        $body = json_decode((string) file_get_contents('php://input'), true);
        return is_array($body) ? $body : $_POST;
    }
}
