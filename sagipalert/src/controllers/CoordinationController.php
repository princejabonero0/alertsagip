<?php

namespace SagipAlert\Controllers;

use SagipAlert\Core\Database;
use SagipAlert\Core\Response;
use SagipAlert\Core\Security;
use SagipAlert\Core\Validator;
use SagipAlert\Middleware\Auth;
use SagipAlert\Services\AuditLogger;
use SagipAlert\Services\SmsService;
use SagipAlert\Core\RoomSecurity;
use SagipAlert\Services\RealtimePublisher;

final class CoordinationController
{
    public static function updateStatus(array $parameters): void
    {
        $user = Auth::requireRole('responder');
        Auth::requireCsrf();
        $incidentId = filter_var($parameters['id'] ?? null, FILTER_VALIDATE_INT);
        $body = self::jsonBody();
        $status = in_array($body['status'] ?? null, ['en_route', 'on_scene', 'resolved'], true)
            ? $body['status'] : null;
        $activity = Validator::requiredString($body['activity'] ?? null, 1000);
        $outcome = Validator::requiredString($body['outcome'] ?? null, 1000);

        if ($incidentId === false || $status === null) {
            Response::json(['error' => 'Incident and valid status are required'], 422);
        }

        $database = Database::connection();
        $database->beginTransaction();
        try {
            $assignment = $database->prepare(
                'SELECT a.*, r.user_id, i.status AS incident_status
                 FROM assignments a
                 JOIN responders r ON r.id=a.responder_id
                 JOIN incidents i ON i.id=a.incident_id
                 WHERE a.incident_id=? AND r.user_id=?
                   AND a.status IN (\'accepted\',\'en_route\',\'on_scene\')
                 ORDER BY a.responded_at DESC LIMIT 1 FOR UPDATE OF a'
            );
            $assignment->execute([(int) $incidentId, (int) $user['id']]);
            $row = $assignment->fetch();
            if (!$row) {
                throw new \InvalidArgumentException('No active accepted assignment found');
            }

            $oldStatus = (string) $row['incident_status'];
            $allowed = match ($status) {
                'en_route' => in_array($oldStatus, ['accepted', 'dispatched'], true),
                'on_scene' => in_array($oldStatus, ['accepted', 'en_route'], true),
                'resolved' => in_array($oldStatus, ['accepted', 'en_route', 'on_scene'], true),
            };
            if (!$allowed) {
                throw new \InvalidArgumentException('This status change is not allowed');
            }

            if ($status === 'en_route') {
                $database->prepare('UPDATE assignments SET status=\'en_route\', en_route_at=now() WHERE id=?')
                    ->execute([(int) $row['id']]);
                $database->prepare('UPDATE incidents SET status=\'en_route\' WHERE id=?')
                    ->execute([(int) $incidentId]);
            } elseif ($status === 'on_scene') {
                $database->prepare('UPDATE assignments SET status=\'on_scene\', on_scene_at=now() WHERE id=?')
                    ->execute([(int) $row['id']]);
                $database->prepare('UPDATE incidents SET status=\'on_scene\' WHERE id=?')
                    ->execute([(int) $incidentId]);
            } else {
                $database->prepare(
                    'UPDATE assignments SET status=\'completed\', completed_at=now(), ended_at=now(), completion_notes=? WHERE id=?'
                )->execute([$outcome, (int) $row['id']]);
                $database->prepare(
                    'UPDATE incidents SET status=\'resolved\', resolved_at=now(), outcome_summary=? WHERE id=?'
                )->execute([$outcome, (int) $incidentId]);
                $database->prepare('UPDATE responder_status SET status=\'active\', updated_at=now() WHERE responder_id=?')
                    ->execute([(int) $row['responder_id']]);
                $database->prepare('UPDATE tracking_tokens tt SET expires_at=now() + INTERVAL \'60 minutes\' FROM reports r WHERE tt.report_id=r.id AND r.incident_id=?')
                    ->execute([(int) $incidentId]);
            }

            $database->prepare(
                'INSERT INTO incident_status_history (incident_id, from_status, to_status, changed_by, note)
                 VALUES (?, ?, ?, ?, ?)'
            )->execute([
                (int) $incidentId,
                $oldStatus,
                $status,
                (int) $user['id'],
                $activity ?? match ($status) {
                    'en_route' => 'Responder en route',
                    'on_scene' => 'Responder arrived on scene',
                    'resolved' => 'Incident response resolved',
                },
            ]);

            if ($activity !== null) {
                $database->prepare(
                    'INSERT INTO incident_activities (incident_id, assignment_id, author_id, description)
                     VALUES (?, ?, ?, ?)'
                )->execute([(int) $incidentId, (int) $row['id'], (int) $user['id'], $activity]);
            }

            $database->commit();
            RealtimePublisher::publishStatus((int) $incidentId, ['status' => $status, 'incidentId' => (int) $incidentId]);
        } catch (\InvalidArgumentException $exception) {
            $database->rollBack();
            Response::json(['error' => $exception->getMessage()], 422);
        } catch (\Throwable $exception) {
            $database->rollBack();
            throw $exception;
        }

        AuditLogger::log('incident.status_changed', 'incident', (string) $incidentId, [
            'status' => $status,
            'assignment_id' => (int) $row['id'],
        ]);
        self::notifyReporters((int) $incidentId, $status);

        Response::json(['ok' => true, 'status' => $status]);
    }

    public static function pingLocation(array $parameters): void
    {
        $user = Auth::requireRole('responder');
        Auth::requireCsrf();
        $incidentId = filter_var($parameters['id'] ?? null, FILTER_VALIDATE_INT);
        $body = self::jsonBody();
        $lat = Validator::latitude($body['lat'] ?? null);
        $lng = Validator::longitude($body['lng'] ?? null);
        $accuracy = is_numeric($body['accuracy_m'] ?? null) ? max(0, (float) $body['accuracy_m']) : null;
        $heading = is_numeric($body['heading'] ?? null) ? max(0, min(360, (float) $body['heading'])) : null;
        $speed = is_numeric($body['speed_mps'] ?? null) ? max(0, (float) $body['speed_mps']) : null;

        if ($incidentId === false || $lat === null || $lng === null) {
            Response::json(['error' => 'Valid incident and GPS coordinates are required'], 422);
        }

        $database = Database::connection();
        $database->beginTransaction();
        try {
            $assignment = $database->prepare(
                'SELECT a.id, a.responder_id, i.status
                 FROM assignments a
                 JOIN responders r ON r.id=a.responder_id
                 JOIN incidents i ON i.id=a.incident_id
                 WHERE a.incident_id=? AND r.user_id=?
                   AND a.status IN (\'accepted\',\'en_route\',\'on_scene\')
                 ORDER BY a.responded_at DESC LIMIT 1 FOR UPDATE OF a'
            );
            $assignment->execute([(int) $incidentId, (int) $user['id']]);
            $row = $assignment->fetch();
            if (!$row) {
                throw new \InvalidArgumentException('Tracking is not active for this incident');
            }

            $minimumSeconds = 3;
            $setting = $database->prepare("SELECT value_int FROM retention_settings WHERE key='location_ping_min_sec'");
            $setting->execute();
            $configured = $setting->fetchColumn();
            if ($configured !== false) {
                $minimumSeconds = (int) $configured;
            }

            $latest = $database->prepare('SELECT received_at FROM location_updates WHERE assignment_id=? ORDER BY received_at DESC LIMIT 1');
            $latest->execute([(int) $row['id']]);
            $last = $latest->fetchColumn();
            if ($last && strtotime((string) $last) > time() - $minimumSeconds) {
                $database->rollBack();
                Response::json(['ok' => true, 'rate_limited' => true, 'message' => 'Location ping accepted with server rate limit'], 200);
            }

            $database->prepare(
                'INSERT INTO location_updates (assignment_id, lat, lng, accuracy_m, heading, speed_mps, recorded_at)
                 VALUES (?, ?, ?, ?, ?, ?, now())'
            )->execute([(int) $row['id'], $lat, $lng, $accuracy, $heading, $speed]);

            $database->prepare(
                'UPDATE responder_status SET last_lat=?, last_lng=?, last_location_at=now(), updated_at=now()
                 WHERE responder_id=?'
            )->execute([$lat, $lng, (int) $row['responder_id']]);

            $database->commit();
            RealtimePublisher::publishLocation((int) $incidentId, [
                'incidentId' => (int) $incidentId,
                'lat' => $lat,
                'lng' => $lng,
                'accuracyM' => $accuracy,
                'heading' => $heading,
                'speedMps' => $speed,
                'recordedAt' => gmdate('c'),
            ]);
        } catch (\InvalidArgumentException $exception) {
            $database->rollBack();
            Response::json(['error' => $exception->getMessage()], 403);
        } catch (\Throwable $exception) {
            $database->rollBack();
            throw $exception;
        }

        AuditLogger::log('responder.location_updated', 'incident', (string) $incidentId, [
            'latitude' => $lat,
            'longitude' => $lng,
        ]);
        Response::json(['ok' => true, 'recorded_at' => gmdate('c')]);
    }

    public static function liveForIncident(array $parameters): void
    {
        $user = Auth::requireRole(['dispatcher', 'admin', 'responder']);
        $incidentId = filter_var($parameters['id'] ?? null, FILTER_VALIDATE_INT);
        if ($incidentId === false) {
            Response::json(['error' => 'Invalid incident identifier'], 422);
        }

        $database = Database::connection();

        if ($user['role'] === 'responder') {
            $ownership = $database->prepare(
                'SELECT a.id FROM assignments a JOIN responders r ON r.id=a.responder_id
                 WHERE a.incident_id=? AND r.user_id=?'
            );
            $ownership->execute([(int) $incidentId, (int) $user['id']]);
            if (!$ownership->fetch()) {
                Response::json(['error' => 'This incident is not assigned to you'], 403);
            }
        }

        $location = $database->prepare(
            'SELECT i.id AS incident_id, i.code, i.status, i.lat AS incident_lat, i.lng AS incident_lng,
                    i.resolved_at,
                    a.id AS assignment_id, a.status AS assignment_status,
                    ru.name AS unit_name, u.full_name AS responder_name,
                    rs.last_lat, rs.last_lng, rs.last_location_at,
                    rs.status AS responder_status
             FROM incidents i
             JOIN assignments a ON a.incident_id=i.id
             JOIN responders r ON r.id=a.responder_id
             JOIN responder_status rs ON rs.responder_id=r.id
             JOIN responder_units ru ON ru.id=r.unit_id
             JOIN users u ON u.id=r.user_id
             WHERE i.id=? AND a.status IN (\'accepted\',\'en_route\',\'on_scene\')
             ORDER BY a.responded_at DESC LIMIT 1'
        );
        $location->execute([(int) $incidentId]);
        $row = $location->fetch();

        Response::json([
            'tracking_active' => $row !== false && !in_array($row['status'], ['resolved', 'closed'], true),
            'room_token' => RoomSecurity::token((int) $incidentId),
            'location' => $row ?: null,
        ]);
    }

    public static function liveStream(array $parameters): void
    {
        $user = Auth::requireRole(['dispatcher', 'admin', 'responder']);
        $incidentId = filter_var($parameters['id'] ?? null, FILTER_VALIDATE_INT);
        if ($incidentId === false) {
            Response::json(['error' => 'Invalid incident identifier'], 422);
        }

        $database = Database::connection();

        if ($user['role'] === 'responder') {
            $ownership = $database->prepare(
                'SELECT a.id FROM assignments a JOIN responders r ON r.id=a.responder_id
                 WHERE a.incident_id=? AND r.user_id=?'
            );
            $ownership->execute([(int) $incidentId, (int) $user['id']]);
            if (!$ownership->fetch()) {
                Response::json(['error' => 'This incident is not assigned to you'], 403);
            }
        }

        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('X-Accel-Buffering: no');
        if (function_exists('apache_setenv')) {
            apache_setenv('no-gzip', '1');
        }

        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline) {
            ob_start();
            $_SERVER['REQUEST_URI'] = '/api/dispatcher/incidents/' . $incidentId;
            $database = Database::connection();
            $statement = $database->prepare(
                'SELECT rs.last_lat, rs.last_lng, rs.last_location_at, i.status
                 FROM incidents i
                 JOIN assignments a ON a.incident_id=i.id
                 JOIN responder_status rs ON rs.responder_id=a.responder_id
                 WHERE i.id=? AND a.status IN (\'accepted\',\'en_route\',\'on_scene\')
                 ORDER BY a.responded_at DESC LIMIT 1'
            );
            $statement->execute([(int) $incidentId]);
            $payload = $statement->fetch() ?: ['status' => 'resolved', 'last_lat' => null, 'last_lng' => null];
            echo 'event: location\n';
            echo 'data: ' . json_encode($payload, JSON_UNESCAPED_SLASHES) . '\n\n';
            ob_end_flush();
            flush();
            if (!empty($payload['status']) && in_array($payload['status'], ['resolved', 'closed'], true)) {
                break;
            }
            sleep(5);
        }
    }

    public static function addActivity(array $parameters): void
    {
        $user = Auth::requireRole(['responder', 'dispatcher', 'admin']);
        Auth::requireCsrf();
        $incidentId = filter_var($parameters['id'] ?? null, FILTER_VALIDATE_INT);
        $body = self::jsonBody();
        $description = Validator::requiredString($body['description'] ?? null, 1000);
        if ($incidentId === false || $description === null) {
            Response::json(['error' => 'Incident and activity description are required'], 422);
        }

        $database = Database::connection();
        $assignmentId = null;
        if ($user['role'] === 'responder') {
            $assignment = $database->prepare(
                'SELECT a.id FROM assignments a JOIN responders r ON r.id=a.responder_id
                 WHERE a.incident_id=? AND r.user_id=? ORDER BY a.assigned_at DESC LIMIT 1'
            );
            $assignment->execute([(int) $incidentId, (int) $user['id']]);
            $assignmentId = $assignment->fetchColumn();
            if (!$assignmentId) {
                Response::json(['error' => 'You are not assigned to this incident'], 403);
            }
        }

        $database->prepare(
            'INSERT INTO incident_activities (incident_id, assignment_id, author_id, description)
             VALUES (?, NULLIF(?, 0), ?, ?)'
        )->execute([(int) $incidentId, (int) ($assignmentId ?: 0), (int) $user['id'], $description]);

        AuditLogger::log('incident.activity_added', 'incident', (string) $incidentId);
        Response::json(['ok' => true], 201);
    }

    public static function liveForGuest(array $parameters): void
    {
        $token = $parameters['token'] ?? '';
        if (!is_string($token) || strlen($token) < 32) {
            Response::json(['error' => 'Invalid tracking token'], 400);
        }

        $database = Database::connection();
        $statement = $database->prepare(
            'SELECT i.id
             FROM tracking_tokens tt
             JOIN reports r ON r.id=tt.report_id
             JOIN incidents i ON i.id=r.incident_id
             WHERE tt.token_hash=? AND tt.revoked=FALSE AND tt.expires_at>now()
             LIMIT 1'
        );
        $statement->execute([Security::opaqueHash($token)]);
        $incident = $statement->fetch();
        if (!$incident) {
            Response::json(['error' => 'Tracking link is invalid or expired'], 404);
        }

        $params = ['id' => (int) $incident['id']];
        $_SESSION['_guest_tracking_incident_id'] = (int) $incident['id'];

        $location = $database->prepare(
            'SELECT i.id AS incident_id, i.code, i.status, i.lat AS incident_lat, i.lng AS incident_lng,
                    i.resolved_at, ru.name AS unit_name, u.full_name AS responder_name,
                    rs.last_lat, rs.last_lng, rs.last_location_at, rs.status AS responder_status
             FROM incidents i
             JOIN assignments a ON a.incident_id=i.id
             JOIN responders r ON r.id=a.responder_id
             JOIN responder_status rs ON rs.responder_id=r.id
             JOIN responder_units ru ON ru.id=r.unit_id
             JOIN users u ON u.id=r.user_id
             WHERE i.id=? AND a.status IN (\'accepted\',\'en_route\',\'on_scene\')
             ORDER BY a.responded_at DESC LIMIT 1'
        );
        $location->execute([(int) $incident['id']]);
        $row = $location->fetch();
        Response::json([
            'tracking_active' => $row !== false && !in_array($row['status'], ['resolved', 'closed'], true),
            'room_token' => RoomSecurity::token((int) $incident['id']),
            'location' => $row ?: null,
        ]);
    }

    public static function close(array $parameters): void
    {
        $user = Auth::requireRole(['dispatcher', 'admin']);
        Auth::requireCsrf();
        $incidentId = filter_var($parameters['id'] ?? null, FILTER_VALIDATE_INT);
        if ($incidentId === false) {
            Response::json(['error' => 'Invalid incident identifier'], 422);
        }

        $database = Database::connection();
        $database->beginTransaction();
        try {
            $incident = $database->prepare('SELECT id, status FROM incidents WHERE id=? FOR UPDATE');
            $incident->execute([(int) $incidentId]);
            $row = $incident->fetch();
            if (!$row) {
                throw new \InvalidArgumentException('Incident not found');
            }
            if ($row['status'] !== 'resolved') {
                throw new \InvalidArgumentException('Only resolved incidents can be closed');
            }

            $database->prepare('UPDATE incidents SET status=\'closed\', closed_at=now() WHERE id=?')
                ->execute([(int) $incidentId]);
            $database->prepare(
                'INSERT INTO incident_status_history (incident_id, from_status, to_status, changed_by, note)
                 VALUES (?, \'resolved\', \'closed\', ?, \'Incident record closed\')'
            )->execute([(int) $incidentId, (int) $user['id']]);
            $database->commit();
        } catch (\InvalidArgumentException $exception) {
            $database->rollBack();
            Response::json(['error' => $exception->getMessage()], 422);
        } catch (\Throwable $exception) {
            $database->rollBack();
            throw $exception;
        }

        AuditLogger::log('incident.closed', 'incident', (string) $incidentId);
        Response::json(['ok' => true, 'status' => 'closed']);
    }

    private static function notifyReporters(int $incidentId, string $status): void
    {
        $template = match ($status) {
            'en_route' => 'responder_en_route',
            'on_scene' => 'responder_on_scene',
            'resolved' => 'incident_resolved',
        };

        $database = Database::connection();
        $reports = $database->prepare(
            'SELECT r.id, r.reporter_phone, r.reporter_name
             FROM reports r WHERE r.incident_id=? AND r.reporter_phone IS NOT NULL'
        );
        $reports->execute([$incidentId]);

        foreach ($reports->fetchAll() as $report) {
            $tracking = $database->prepare('SELECT token_hash FROM tracking_tokens WHERE report_id=? AND revoked=FALSE ORDER BY id DESC LIMIT 1');
            $tracking->execute([(int) $report['id']]);
            $link = '';
            $tokenHash = $tracking->fetchColumn();
            if ($tokenHash) {
                // Existing tracking links use random raw tokens and cannot be reconstructed from hash.
                // The SMS body therefore directs reporters to the system's public tracking entry page.
                $base = rtrim((string) env('APP_URL', ''), '/');
                $link = $base !== '' ? ' Tracking: ' . $base . '/track' : '';
            }

            $message = match ($status) {
                'en_route' => 'SagipAlert: The responder is en route.' . $link,
                'on_scene' => 'SagipAlert: The responder is on scene.' . $link,
                'resolved' => 'SagipAlert: The incident has been resolved. You may submit feedback.' . $link,
            };
            SmsService::queueAndSend((int) $report['id'], $incidentId, (string) $report['reporter_phone'], $template, 'en', $message);
        }

        $database->prepare(
            'INSERT INTO notifications (user_id, incident_id, title, body)
             SELECT DISTINCT reporter_user_id, ?::bigint, ?::text, ?::text FROM reports
             WHERE incident_id=?::bigint AND reporter_user_id IS NOT NULL'
        )->execute([$incidentId, 'Incident status updated', $message ?? 'The incident status changed.', $incidentId]);
    }

    private static function jsonBody(): array
    {
        $body = json_decode((string) file_get_contents('php://input'), true);
        return is_array($body) ? $body : $_POST;
    }
}
