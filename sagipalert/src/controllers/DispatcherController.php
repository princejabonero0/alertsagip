<?php

namespace SagipAlert\Controllers;

use SagipAlert\Core\Database;
use SagipAlert\Core\Response;
use SagipAlert\Core\Validator;
use SagipAlert\Middleware\Auth;
use SagipAlert\Services\AuditLogger;

final class DispatcherController
{
    public static function queue(): void
    {
        Auth::requireRole(['dispatcher', 'admin']);
        $query = self::queryParams();
        $status = in_array($query['status'] ?? null, ['reported','needs_info','verified','rejected','dispatched','accepted','en_route','on_scene','resolved','closed'], true)
            ? $query['status'] : null;
        $priority = in_array($query['priority'] ?? null, ['low','medium','high','critical'], true) ? $query['priority'] : null;
        $type = in_array($query['type'] ?? null, ['vehicular','fire','medical','disaster','other'], true) ? $query['type'] : null;

        $database = Database::connection();
        $conditions = [];
        $parameters = [];
        if ($status !== null) {
            $conditions[] = 'i.status = ?'; $parameters[] = $status;
        }
        if ($priority !== null) {
            $conditions[] = 'i.priority = ?'; $parameters[] = $priority;
        }
        if ($type !== null) {
            $conditions[] = 'i.type = ?'; $parameters[] = $type;
        }
        $search = Validator::requiredString($query['search'] ?? null, 100);
        if ($search !== null) {
            $conditions[] = '(i.code ILIKE ? OR i.address_text ILIKE ? OR i.description ILIKE ?)';
            $needle = '%' . $search . '%'; $parameters[] = $needle; $parameters[] = $needle; $parameters[] = $needle;
        }
        $where = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';

        $statement = $database->prepare(
            'SELECT i.id, i.code, i.type, i.description, i.status, i.priority, i.severity,
                    i.lat, i.lng, i.address_text, i.trust, i.created_at, i.verified_at,
                    i.resolved_at, b.name AS barangay_name,
                    (SELECT COUNT(*) FROM incident_links il WHERE il.incident_id=i.id OR il.linked_incident_id=i.id) AS link_count
             FROM incidents i
             LEFT JOIN barangays b ON b.id=i.barangay_id
             ' . $where . '
             ORDER BY CASE i.priority WHEN \'critical\' THEN 1 WHEN \'high\' THEN 2 WHEN \'medium\' THEN 3 ELSE 4 END,
                      i.created_at DESC'
        );
        $statement->execute($parameters);
        Response::json(['incidents' => $statement->fetchAll()]);
    }

    public static function show(array $parameters): void
    {
        Auth::requireRole(['dispatcher', 'admin']);
        $id = filter_var($parameters['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false) {
            Response::json(['error' => 'Invalid incident identifier'], 422);
        }

        $database = Database::connection();
        $statement = $database->prepare(
            'SELECT i.*, b.name AS barangay_name
             FROM incidents i LEFT JOIN barangays b ON b.id=i.barangay_id WHERE i.id=?'
        );
        $statement->execute([(int) $id]);
        $incident = $statement->fetch();
        if (!$incident) {
            Response::json(['error' => 'Incident not found'], 404);
        }

        $reports = $database->prepare(
            'SELECT r.id, r.reporter_name, r.reporter_phone, r.reporter_phone_hash, r.phone_masked_at,
                    r.phone_verified, r.report_type, r.description, r.lat, r.lng, r.location_source,
                    r.address_text, r.submitted_offline, r.is_panic, r.created_at
             FROM reports r WHERE r.incident_id=? ORDER BY r.created_at'
        );
        $reports->execute([(int) $id]);

        $attempts = $database->prepare(
            'SELECT ca.*, u.full_name AS dispatcher_name
             FROM contact_attempts ca JOIN users u ON u.id=ca.dispatcher_id
             WHERE ca.incident_id=? ORDER BY ca.created_at DESC'
        );
        $attempts->execute([(int) $id]);

        $history = $database->prepare(
            'SELECT h.*, u.full_name AS changed_by_name
             FROM incident_status_history h LEFT JOIN users u ON u.id=h.changed_by
             WHERE h.incident_id=? ORDER BY h.created_at'
        );
        $history->execute([(int) $id]);

        $links = $database->prepare(
            'SELECT il.*, i.code AS candidate_code, i.status AS candidate_status,
                    li.code AS linked_code, li.status AS linked_status
             FROM incident_links il
             JOIN incidents i ON i.id=il.incident_id
             JOIN incidents li ON li.id=il.linked_incident_id
             WHERE il.incident_id=? OR il.linked_incident_id=?
             ORDER BY il.created_at DESC'
        );
        $links->execute([(int) $id, (int) $id]);

        AuditLogger::log('incident.contact_details_viewed', 'incident', (string) $id);

        Response::json([
            'incident' => $incident,
            'reports' => $reports->fetchAll(),
            'contact_attempts' => $attempts->fetchAll(),
            'timeline' => $history->fetchAll(),
            'links' => $links->fetchAll(),
        ]);
    }

    public static function verify(array $parameters): void
    {
        $dispatcher = Auth::requireRole(['dispatcher', 'admin']);
        Auth::requireCsrf();
        $id = filter_var($parameters['id'] ?? null, FILTER_VALIDATE_INT);
        $body = self::jsonBody();
        $verification = in_array($body['verification'] ?? null, ['verified','needs_info','rejected'], true)
            ? $body['verification'] : null;
        $priority = in_array($body['priority'] ?? null, ['low','medium','high','critical'], true)
            ? $body['priority'] : null;
        $severity = in_array($body['severity'] ?? null, ['minor','moderate','severe'], true)
            ? $body['severity'] : null;
        $reason = Validator::requiredString($body['reason'] ?? null, 500);

        if ($id === false || $verification === null) {
            Response::json(['error' => 'Invalid incident or verification status'], 422);
        }
        if ($verification === 'rejected' && $reason === null) {
            Response::json(['error' => 'A rejection reason is required'], 422);
        }
        if ($verification === 'verified' && ($priority === null || $severity === null)) {
            Response::json(['error' => 'Priority and severity are required for verified reports'], 422);
        }

        $database = Database::connection();
        $database->beginTransaction();
        try {
            $row = $database->prepare('SELECT id, status, trust FROM incidents WHERE id=? FOR UPDATE');
            $row->execute([(int) $id]);
            $incident = $row->fetch();
            if (!$incident) {
                throw new \RuntimeException('Incident not found');
            }

            $status = match ($verification) {
                'verified' => 'verified',
                'needs_info' => 'needs_info',
                'rejected' => 'rejected',
            };

            $database->prepare(
                'UPDATE incidents SET status=?, priority=COALESCE(?, priority), severity=COALESCE(?, severity),
                                     trust=?, rejection_reason=?, verified_at=CASE WHEN ?=\'verified\' THEN now() ELSE verified_at END
                 WHERE id=?'
            )->execute([
                $status,
                $priority,
                $severity,
                $verification === 'verified' ? 'verified' : 'unverified',
                $reason,
                $status,
                (int) $id,
            ]);

            $database->prepare(
                'INSERT INTO incident_status_history (incident_id, from_status, to_status, changed_by, note)
                 VALUES (?, ?, ?, ?, ?)'
            )->execute([(int) $id, $incident['status'], $status, (int) $dispatcher['id'], $reason]);

            $database->commit();
        } catch (\RuntimeException $exception) {
            $database->rollBack();
            Response::json(['error' => $exception->getMessage()], 404);
        } catch (\Throwable $exception) {
            $database->rollBack();
            throw $exception;
        }

        AuditLogger::log('incident.verification.updated', 'incident', (string) $id, [
            'verification' => $verification,
            'priority' => $priority,
            'severity' => $severity,
        ]);

        Response::json(['ok' => true, 'status' => $status]);
    }

    public static function contact(array $parameters): void
    {
        $dispatcher = Auth::requireRole(['dispatcher', 'admin']);
        Auth::requireCsrf();
        $id = filter_var($parameters['id'] ?? null, FILTER_VALIDATE_INT);
        $body = self::jsonBody();
        $reportId = filter_var($body['report_id'] ?? null, FILTER_VALIDATE_INT);
        $method = in_array($body['method'] ?? null, ['call','sms'], true) ? $body['method'] : null;
        $outcome = in_array($body['outcome'] ?? null, ['reached','no_answer','wrong_number','refused','sms_sent'], true)
            ? $body['outcome'] : null;
        $notes = Validator::requiredString($body['notes'] ?? null, 255);

        if ($id === false || $method === null || $outcome === null) {
            Response::json(['error' => 'Incident, method, and contact outcome are required'], 422);
        }

        $database = Database::connection();
        $database->beginTransaction();
        try {
            $exists = $database->prepare('SELECT id FROM incidents WHERE id=?');
            $exists->execute([(int) $id]);
            if (!$exists->fetch()) {
                throw new \RuntimeException('Incident not found');
            }

            $database->prepare(
                'INSERT INTO contact_attempts (incident_id, report_id, dispatcher_id, method, outcome, notes)
                 VALUES (?, NULLIF(?, 0), ?, ?, ?, ?)'
            )->execute([
                (int) $id,
                $reportId === false ? null : (int) $reportId,
                (int) $dispatcher['id'],
                $method,
                $outcome,
                $notes,
            ]);
            $database->commit();
        } catch (\RuntimeException $exception) {
            $database->rollBack();
            Response::json(['error' => $exception->getMessage()], 404);
        } catch (\Throwable $exception) {
            $database->rollBack();
            throw $exception;
        }

        AuditLogger::log('incident.contact_attempt_logged', 'incident', (string) $id, [
            'method' => $method,
            'outcome' => $outcome,
        ]);
        Response::json(['ok' => true]);
    }

    public static function archive(): void
    {
        Auth::requireRole(['dispatcher', 'admin']);
        $query = self::queryParams();
        $conditions = [];
        $parameters = [];

        if (!empty($query['from'])) {
            $conditions[] = 'i.created_at >= ?::timestamptz'; $parameters[] = $query['from'];
        }
        if (!empty($query['to'])) {
            $conditions[] = 'i.created_at < (?::timestamptz + INTERVAL \'1 day\')'; $parameters[] = $query['to'];
        }
        $type = in_array($query['type'] ?? null, ['vehicular','fire','medical','disaster','other'], true) ? $query['type'] : null;
        $status = in_array($query['status'] ?? null, ['reported','needs_info','verified','rejected','dispatched','accepted','en_route','on_scene','resolved','closed'], true) ? $query['status'] : null;
        $barangay = filter_var($query['barangay_id'] ?? null, FILTER_VALIDATE_INT);
        $priority = in_array($query['priority'] ?? null, ['low','medium','high','critical'], true) ? $query['priority'] : null;

        if ($type) { $conditions[] = 'i.type=?'; $parameters[] = $type; }
        if ($status) { $conditions[] = 'i.status=?'; $parameters[] = $status; }
        if ($barangay !== false) { $conditions[] = 'i.barangay_id=?'; $parameters[] = (int) $barangay; }
        if ($priority) { $conditions[] = 'i.priority=?'; $parameters[] = $priority; }

        $where = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';
        $database = Database::connection();
        $statement = $database->prepare(
            'SELECT i.id, i.code, i.type, i.description, i.status, i.priority, i.severity,
                    i.created_at, i.resolved_at, i.closed_at, b.name AS barangay_name
             FROM incidents i LEFT JOIN barangays b ON b.id=i.barangay_id ' . $where . '
             ORDER BY i.created_at DESC'
        );
        $statement->execute($parameters);
        Response::json(['incidents' => $statement->fetchAll()]);
    }

    public static function duplicateAction(array $parameters): void
    {
        $dispatcher = Auth::requireRole(['dispatcher', 'admin']);
        Auth::requireCsrf();
        $incidentId = filter_var($parameters['id'] ?? null, FILTER_VALIDATE_INT);
        $body = self::jsonBody();
        $linkedId = filter_var($body['linked_incident_id'] ?? null, FILTER_VALIDATE_INT);
        $action = in_array($body['action'] ?? null, ['merge', 'dismiss'], true) ? $body['action'] : null;

        if ($incidentId === false || $linkedId === false || $action === null) {
            Response::json(['error' => 'Incident, linked incident, and duplicate action are required'], 422);
        }

        $database = Database::connection();
        $database->beginTransaction();
        try {
            $candidateA = $database->prepare('SELECT id, created_at FROM incidents WHERE id=? FOR UPDATE');
            $candidateA->execute([(int) $incidentId]);
            $candidateB = $database->prepare('SELECT id, created_at FROM incidents WHERE id=? FOR UPDATE');
            $candidateB->execute([(int) $linkedId]);
            $a = $candidateA->fetch();
            $b = $candidateB->fetch();

            if (!$a || !$b || (int) $incidentId === (int) $linkedId) {
                throw new \InvalidArgumentException('Invalid incidents');
            }

            if ($action === 'dismiss') {
                $database->prepare(
                    'UPDATE incident_links SET link_type=\'dismissed\', confirmed_by=?
                     WHERE (incident_id=? AND linked_incident_id=?)
                        OR (incident_id=? AND linked_incident_id=?)'
                )->execute([(int) $dispatcher['id'], (int) $incidentId, (int) $linkedId,
                            (int) $linkedId, (int) $incidentId]);
            } else {
                $primaryId = strtotime((string) $a['created_at']) <= strtotime((string) $b['created_at'])
                    ? (int) $incidentId : (int) $linkedId;
                $secondaryId = $primaryId === (int) $incidentId ? (int) $linkedId : (int) $incidentId;

                $database->prepare('UPDATE incidents SET primary_incident_id=? WHERE id=?')
                    ->execute([$primaryId, $secondaryId]);
                $database->prepare(
                    'UPDATE incident_links SET link_type=\'merged\', confirmed_by=?
                     WHERE (incident_id=? AND linked_incident_id=?)
                        OR (incident_id=? AND linked_incident_id=?)'
                )->execute([(int) $dispatcher['id'], $secondaryId, $primaryId, $primaryId, $secondaryId]);
            }
            $database->commit();
        } catch (\InvalidArgumentException $exception) {
            $database->rollBack();
            Response::json(['error' => $exception->getMessage()], 422);
        } catch (\Throwable $exception) {
            $database->rollBack();
            throw $exception;
        }

        AuditLogger::log('incident.duplicate.' . $action, 'incident', (string) $incidentId, [
            'linked_incident_id' => (int) $linkedId,
        ]);
        Response::json(['ok' => true, 'action' => $action]);
    }

    public static function alerts(): void
    {
        Auth::requireRole(['dispatcher', 'admin']);
        $database = Database::connection();
        $alerts = $database->query(
            'SELECT ea.id, ea.reason, ea.raised_at, ea.acknowledged_at,
                    i.id AS incident_id, i.code, i.type, i.priority, i.status,
                    b.name AS barangay_name
             FROM escalation_alerts ea
             JOIN incidents i ON i.id=ea.incident_id
             LEFT JOIN barangays b ON b.id=i.barangay_id
             WHERE ea.acknowledged_at IS NULL
             ORDER BY ea.raised_at DESC'
        )->fetchAll();
        Response::json(['alerts' => $alerts]);
    }

    public static function acknowledgeAlert(array $parameters): void
    {
        $dispatcher = Auth::requireRole(['dispatcher', 'admin']);
        Auth::requireCsrf();
        $id = filter_var($parameters['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false) {
            Response::json(['error' => 'Invalid alert identifier'], 422);
        }

        $database = Database::connection();
        $database->prepare(
            'UPDATE escalation_alerts SET acknowledged_by=?, acknowledged_at=now() WHERE id=? AND acknowledged_at IS NULL'
        )->execute([(int) $dispatcher['id'], (int) $id]);
        AuditLogger::log('escalation.alert_acknowledged', 'escalation_alert', (string) $id);
        Response::json(['ok' => true]);
    }

    private static function queryParams(): array
    {
        $query = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY);
        parse_str($query ?: '', $parameters);
        return $parameters;
    }

    private static function jsonBody(): array
    {
        $body = json_decode((string) file_get_contents('php://input'), true);
        return is_array($body) ? $body : $_POST;
    }
}
