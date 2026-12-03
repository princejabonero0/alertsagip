<?php

namespace SagipAlert\Services;

use SagipAlert\Core\Database;

final class EscalationService
{
    public static function raise(int $incidentId, string $reason): void
    {
        if (!in_array($reason, ['no_accept','declined','timeout','unattended_queue'], true)) {
            throw new \InvalidArgumentException('Invalid escalation reason');
        }

        $database = Database::connection();
        $statement = $database->prepare(
            'INSERT INTO escalation_alerts (incident_id, reason)
             SELECT ?, ?
             WHERE NOT EXISTS (
               SELECT 1 FROM escalation_alerts
               WHERE incident_id=? AND reason=? AND acknowledged_at IS NULL
             )'
        );
        $statement->execute([$incidentId, $reason, $incidentId, $reason]);
    }

    public static function processAssignmentTimeouts(): int
    {
        $database = Database::connection();
        $expired = $database->prepare(
            'SELECT a.id, a.incident_id, i.priority
             FROM assignments a JOIN incidents i ON i.id=a.incident_id
             WHERE a.status=\'pending\' AND a.timeout_at <= now()
               AND a.timeout_alerted_at IS NULL'
        );
        $expired->execute();
        $count = 0;

        foreach ($expired->fetchAll() as $assignment) {
            $database->beginTransaction();
            try {
                $database->prepare(
                    'UPDATE assignments SET status=\'timed_out\', timeout_alerted_at=now(), ended_at=now() WHERE id=? AND status=\'pending\''
                )->execute([(int) $assignment['id']]);

                $database->prepare(
                    'UPDATE responder_status rs SET status=\'active\', updated_at=now()
                     FROM responders r
                     WHERE rs.responder_id=r.id AND r.id=(SELECT responder_id FROM assignments WHERE id=?)
                       AND rs.status=\'busy\''
                )->execute([(int) $assignment['id']]);

                $database->prepare(
                    'INSERT INTO incident_status_history (incident_id, from_status, to_status, changed_by, note)
                     VALUES (?, \'dispatched\', \'declined\', NULL, \'Assignment timed out; awaiting reassignment\')'
                )->execute([(int) $assignment['incident_id']]);

                $database->prepare('UPDATE incidents SET status=\'dispatched\' WHERE id=? AND status=\'dispatched\'')
                    ->execute([(int) $assignment['incident_id']]);

                self::raise((int) $assignment['incident_id'], 'timeout');
                $database->commit();
                $count++;
            } catch (\Throwable $exception) {
                $database->rollBack();
                throw $exception;
            }
        }

        return $count;
    }
}
