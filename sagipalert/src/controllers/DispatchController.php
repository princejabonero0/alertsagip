<?php

namespace SagipAlert\Controllers;

use SagipAlert\Core\Database;
use SagipAlert\Core\Response;
use SagipAlert\Core\Validator;
use SagipAlert\Middleware\Auth;
use SagipAlert\Services\AuditLogger;
use SagipAlert\Services\EscalationService;
use SagipAlert\Services\SmsService;

final class DispatchController
{
    public static function availability(): void
    {
        Auth::requireRole(['dispatcher', 'admin']);
        $database = Database::connection();
        $rows = $database->query(
            'SELECT r.id AS responder_id, u.full_name, u.phone, u.language,
                    ru.id AS unit_id, ru.name AS unit_name, ru.agency,
                    r.badge_label, rs.status, rs.last_lat, rs.last_lng, rs.last_location_at,
                    rs.updated_at
             FROM responders r
             JOIN users u ON u.id=r.user_id
             JOIN responder_units ru ON ru.id=r.unit_id
             JOIN responder_status rs ON rs.responder_id=r.id
             WHERE u.is_active=TRUE AND ru.is_active=TRUE
             ORDER BY CASE rs.status WHEN \'active\' THEN 1 WHEN \'busy\' THEN 2 ELSE 3 END,
                      ru.name, u.full_name'
        )->fetchAll();
        Response::json(['responders' => $rows]);
    }

    public static function suggestions(array $parameters): void
    {
        Auth::requireRole(['dispatcher', 'admin']);
        $id = filter_var($parameters['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false) {
            Response::json(['error' => 'Invalid incident identifier'], 422);
        }

        $database = Database::connection();
        $incident = $database->prepare('SELECT id, lat, lng, status, priority FROM incidents WHERE id=?');
        $incident->execute([(int) $id]);
        $incidentRow = $incident->fetch();
        if (!$incidentRow) {
            Response::json(['error' => 'Incident not found'], 404);
        }

        $responders = $database->prepare(
            'SELECT r.id AS responder_id, u.full_name, ru.id AS unit_id, ru.name AS unit_name, ru.agency,
                    r.badge_label, rs.status, rs.last_lat, rs.last_lng,
                    CASE WHEN rs.last_lat IS NULL OR rs.last_lng IS NULL THEN NULL ELSE
                    (6371000 * acos(COS(RADIANS(?)) * COS(RADIANS(rs.last_lat))
                     * COS(RADIANS(rs.last_lng) - RADIANS(?)) + SIN(RADIANS(?)) * SIN(RADIANS(rs.last_lat))))
                    END AS distance_m
             FROM responders r
             JOIN users u ON u.id=r.user_id
             JOIN responder_units ru ON ru.id=r.unit_id
             JOIN responder_status rs ON rs.responder_id=r.id
             WHERE rs.status=\'active\' AND u.is_active=TRUE AND ru.is_active=TRUE
             ORDER BY distance_m ASC NULLS LAST, ru.name, u.full_name'
        );
        $responders->execute([(float) $incidentRow['lat'], (float) $incidentRow['lng'], (float) $incidentRow['lat']]);
        $rows = $responders->fetchAll();

        foreach ($rows as &$row) {
            $distance = $row['distance_m'] === null ? null : (int) round((float) $row['distance_m']);
            $row['distance_m'] = $distance;
            $row['eta_seconds'] = $distance === null ? null : (int) round($distance / 8.333);
            $row['suggestion_only'] = true;
        }
        unset($row);

        Response::json(['suggestions' => $rows]);
    }

    public static function assign(array $parameters): void
    {
        $dispatcher = Auth::requireRole(['dispatcher', 'admin']);
        Auth::requireCsrf();
        $incidentId = filter_var($parameters['id'] ?? null, FILTER_VALIDATE_INT);
        $body = self::jsonBody();
        $responderId = filter_var($body['responder_id'] ?? null, FILTER_VALIDATE_INT);

        if ($incidentId === false || $responderId === false) {
            Response::json(['error' => 'Incident and responder are required'], 422);
        }

        $database = Database::connection();
        $database->beginTransaction();
        try {
            $incident = $database->prepare('SELECT id, status, priority, severity, lat, lng FROM incidents WHERE id=? FOR UPDATE');
            $incident->execute([(int) $incidentId]);
            $incidentRow = $incident->fetch();
            if (!$incidentRow) {
                throw new \InvalidArgumentException('Incident not found');
            }
            if (!in_array($incidentRow['status'], ['verified','dispatched','reported','needs_info'], true)) {
                throw new \InvalidArgumentException('Incident is not available for assignment');
            }
            if ($incidentRow['priority'] === null || $incidentRow['severity'] === null) {
                throw new \InvalidArgumentException('Priority and severity must be set before dispatch');
            }

            $responder = $database->prepare(
                'SELECT r.id, r.unit_id, rs.status, ru.name AS unit_name,
                        u.full_name, u.phone, u.language,
                        rs.last_lat, rs.last_lng
                 FROM responders r
                 JOIN responder_status rs ON rs.responder_id=r.id
                 JOIN responder_units ru ON ru.id=r.unit_id
                 JOIN users u ON u.id=r.user_id
                 WHERE r.id=? AND rs.status=\'active\' AND u.is_active=TRUE AND ru.is_active=TRUE
                 FOR UPDATE OF rs'
            );
            $responder->execute([(int) $responderId]);
            $responderRow = $responder->fetch();
            if (!$responderRow) {
                throw new \InvalidArgumentException('Responder is not active or available');
            }

            $liveAssignment = $database->prepare(
                'SELECT id FROM assignments WHERE responder_id=? AND status IN (\'pending\',\'accepted\',\'en_route\',\'on_scene\') LIMIT 1'
            );
            $liveAssignment->execute([(int) $responderId]);
            if ($liveAssignment->fetch()) {
                throw new \InvalidArgumentException('Responder already has a live assignment');
            }

            $setting = $database->prepare("SELECT value_int FROM retention_settings WHERE key='assign_timeout_sec'");
            $setting->execute();
            $timeoutSeconds = (int) ($setting->fetchColumn() ?: 120);

            $distance = null;
            $eta = null;
            if ($responderRow['last_lat'] !== null && $responderRow['last_lng'] !== null) {
                $distanceStatement = $database->prepare(
                    'SELECT 6371000 * acos(COS(RADIANS(?)) * COS(RADIANS(?)) * COS(RADIANS(?) - RADIANS(?)) + SIN(RADIANS(?)) * SIN(RADIANS(?)))'
                );
                $distanceStatement->execute([
                    (float) $incidentRow['lat'], (float) $responderRow['last_lat'],
                    (float) $responderRow['last_lng'], (float) $incidentRow['lng'],
                    (float) $incidentRow['lat'], (float) $responderRow['last_lat'],
                ]);
                $distance = (int) round((float) $distanceStatement->fetchColumn());
                $eta = (int) round($distance / 8.333);
            }

            $assignment = $database->prepare(
                'INSERT INTO assignments (incident_id, responder_id, unit_id, assigned_by, status,
                                          suggested_distance_m, eta_seconds, assigned_at, timeout_at)
                 VALUES (?, ?, ?, ?, \'pending\', ?, ?, now(), NOW() + (? * INTERVAL \'1 second\')) RETURNING id'
            );
            $assignment->execute([
                (int) $incidentId,
                (int) $responderId,
                (int) $responderRow['unit_id'],
                (int) $dispatcher['id'],
                $distance,
                $eta,
                $timeoutSeconds,
            ]);
            $assignmentId = (int) $assignment->fetchColumn();

            $database->prepare('UPDATE responder_status SET status=\'busy\', updated_at=now() WHERE responder_id=?')
                ->execute([(int) $responderId]);

            $oldStatus = (string) $incidentRow['status'];
            $database->prepare('UPDATE incidents SET status=\'dispatched\' WHERE id=?')
                ->execute([(int) $incidentId]);
            $database->prepare(
                'INSERT INTO incident_status_history (incident_id, from_status, to_status, changed_by, note)
                 VALUES (?, ?, \'dispatched\', ?, \'Responder assignment offered\')'
            )->execute([(int) $incidentId, $oldStatus, (int) $dispatcher['id']]);

            $database->prepare(
                'INSERT INTO notifications (user_id, incident_id, title, body)
                 VALUES (?, ?, \'New incident assignment\', ?)'
            )->execute([
                (int) $database->query("SELECT user_id FROM responders WHERE id=" . (int) $responderId)->fetchColumn(),
                (int) $incidentId,
                'New emergency assignment. Open SagipAlert to accept or decline.',
            ]);

            $database->commit();
        } catch (\InvalidArgumentException $exception) {
            $database->rollBack();
            Response::json(['error' => $exception->getMessage()], 422);
        } catch (\Throwable $exception) {
            $database->rollBack();
            throw $exception;
        }

        AuditLogger::log('incident.assigned', 'incident', (string) $incidentId, [
            'assignment_id' => $assignmentId,
            'responder_id' => (int) $responderId,
        ]);
        Response::json(['ok' => true, 'assignment_id' => $assignmentId], 201);
    }

    public static function assignmentResponse(array $parameters): void
    {
        $user = Auth::requireRole('responder');
        Auth::requireCsrf();
        $assignmentId = filter_var($parameters['id'] ?? null, FILTER_VALIDATE_INT);
        $body = self::jsonBody();
        $action = in_array($body['action'] ?? null, ['accept','decline'], true) ? $body['action'] : null;
        $reason = Validator::requiredString($body['reason'] ?? null, 500);

        if ($assignmentId === false || $action === null) {
            Response::json(['error' => 'Assignment and response action are required'], 422);
        }
        if ($action === 'decline' && $reason === null) {
            Response::json(['error' => 'A decline reason is required'], 422);
        }

        $database = Database::connection();
        $database->beginTransaction();
        try {
            $assignment = $database->prepare(
                'SELECT a.*, r.user_id, rs.status AS availability
                 FROM assignments a
                 JOIN responders r ON r.id=a.responder_id
                 JOIN responder_status rs ON rs.responder_id=r.id
                 WHERE a.id=? AND r.user_id=? FOR UPDATE OF a'
            );
            $assignment->execute([(int) $assignmentId, (int) $user['id']]);
            $row = $assignment->fetch();
            if (!$row) {
                throw new \InvalidArgumentException('Assignment not found for this responder');
            }
            if ($row['status'] !== 'pending') {
                throw new \InvalidArgumentException('Assignment has already been responded to');
            }

            if ($action === 'accept') {
                $database->prepare(
                    'UPDATE assignments SET status=\'accepted\', responded_at=now(), ended_at=NULL WHERE id=?'
                )->execute([(int) $assignmentId]);
                $database->prepare('UPDATE responder_status SET status=\'busy\', updated_at=now() WHERE responder_id=?')
                    ->execute([(int) $row['responder_id']]);
                $database->prepare('UPDATE incidents SET status=\'accepted\' WHERE id=?')
                    ->execute([(int) $row['incident_id']]);
                $database->prepare(
                    'INSERT INTO incident_status_history (incident_id, from_status, to_status, changed_by, note)
                     VALUES (?, \'dispatched\', \'accepted\', ?, \'Responder accepted assignment\')'
                )->execute([(int) $row['incident_id'], (int) $user['id']]);
            } else {
                $database->prepare(
                    'UPDATE assignments SET status=\'declined\', decline_reason=?, responded_at=now(), ended_at=now() WHERE id=?'
                )->execute([$reason, (int) $assignmentId]);
                $database->prepare('UPDATE responder_status SET status=\'active\', updated_at=now() WHERE responder_id=?')
                    ->execute([(int) $row['responder_id']]);
                $database->prepare(
                    'UPDATE incidents SET status=\'dispatched\' WHERE id=?'
                )->execute([(int) $row['incident_id']]);
                $database->prepare(
                    'INSERT INTO incident_status_history (incident_id, from_status, to_status, changed_by, note)
                     VALUES (?, \'dispatched\', \'dispatched\', ?, ?)'
                )->execute([(int) $row['incident_id'], (int) $user['id'], 'Assignment declined: ' . $reason]);
                EscalationService::raise((int) $row['incident_id'], 'declined');

                $database->prepare(
                    'INSERT INTO notifications (user_id, incident_id, title, body)
                     SELECT id, ?, \'Responder declined assignment\', ? FROM users WHERE role=\'dispatcher\''
                )->execute([(int) $row['incident_id'], 'A responder declined and reassignment is required: ' . $reason]);
            }
            $database->commit();
        } catch (\InvalidArgumentException $exception) {
            $database->rollBack();
            Response::json(['error' => $exception->getMessage()], 422);
        } catch (\Throwable $exception) {
            $database->rollBack();
            throw $exception;
        }

        AuditLogger::log('incident.assignment.' . $action, 'assignment', (string) $assignmentId, [
            'incident_id' => (int) $row['incident_id'],
            'reason' => $action === 'decline' ? $reason : null,
        ]);
        Response::json(['ok' => true, 'action' => $action]);
    }

    public static function responderAssignments(): void
    {
        $user = Auth::requireRole('responder');
        $database = Database::connection();
        $statement = $database->prepare(
            'SELECT a.id, a.status, a.assigned_at, a.timeout_at, a.decline_reason,
                    i.id AS incident_id, i.code, i.type, i.description, i.priority, i.severity,
                    i.lat, i.lng, i.address_text, i.status AS incident_status
             FROM assignments a
             JOIN responders r ON r.id=a.responder_id
             JOIN incidents i ON i.id=a.incident_id
             WHERE r.user_id=? AND a.status IN (\'pending\',\'accepted\',\'en_route\',\'on_scene\')
             ORDER BY a.assigned_at DESC'
        );
        $statement->execute([(int) $user['id']]);
        Response::json(['assignments' => $statement->fetchAll()]);
    }

    public static function responderAvailability(): void
    {
        $user = Auth::requireRole('responder');
        Auth::requireCsrf();
        $body = self::jsonBody();
        $status = in_array($body['status'] ?? null, ['active','inactive'], true) ? $body['status'] : null;
        if ($status === null) {
            Response::json(['error' => 'Status must be active or inactive'], 422);
        }

        $database = Database::connection();
        $database->beginTransaction();
        try {
            $responder = $database->prepare('SELECT r.id FROM responders r WHERE r.user_id=?');
            $responder->execute([(int) $user['id']]);
            $row = $responder->fetch();
            if (!$row) {
                throw new \InvalidArgumentException('Responder profile not found');
            }

            $live = $database->prepare(
                'SELECT id FROM assignments WHERE responder_id=? AND status IN (\'pending\',\'accepted\',\'en_route\',\'on_scene\') LIMIT 1'
            );
            $live->execute([(int) $row['id']]);
            if ($live->fetch() && $status === 'inactive') {
                throw new \InvalidArgumentException('Cannot become inactive while handling an assignment');
            }

            $database->prepare('UPDATE responder_status SET status=?, updated_at=now() WHERE responder_id=?')
                ->execute([$status, (int) $row['id']]);
            $database->commit();
        } catch (\InvalidArgumentException $exception) {
            $database->rollBack();
            Response::json(['error' => $exception->getMessage()], 403);
        } catch (\Throwable $exception) {
            $database->rollBack();
            throw $exception;
        }

        AuditLogger::log('responder.availability_changed', 'responder', (string) $row['id'], ['status' => $status]);
        Response::json(['ok' => true, 'status' => $status]);
    }

    private static function jsonBody(): array
    {
        $body = json_decode((string) file_get_contents('php://input'), true);
        return is_array($body) ? $body : $_POST;
    }
}
