<?php

namespace SagipAlert\Services;

use SagipAlert\Core\Database;

final class DuplicateLinkService
{
    public static function mergePair(int $incidentId, int $linkedIncidentId, int $dispatcherId): void
    {
        $database = Database::connection();
        $database->beginTransaction();
        try {
            $candidate = $database->prepare('SELECT id, status FROM incidents WHERE id=? FOR UPDATE');
            $candidate->execute([$incidentId]);
            $candidateIncident = $candidate->fetch();
            $linked = $database->prepare('SELECT id, status FROM incidents WHERE id=? FOR UPDATE');
            $linked->execute([$linkedIncidentId]);
            $linkedIncident = $linked->fetch();

            if (!$candidateIncident || !$linkedIncident || $incidentId === $linkedIncidentId) {
                throw new \InvalidArgumentException('Invalid duplicate link');
            }

            $older = strtotime((string) $linkedIncident['id']) <= strtotime((string) $candidateIncident['id'])
                ? $linkedIncidentId : $incidentId;
            $newer = $older === $incidentId ? $linkedIncidentId : $incidentId;

            $database->prepare('UPDATE incidents SET primary_incident_id=? WHERE id=?')
                ->execute([$older, $newer]);
            $database->prepare(
                'UPDATE incident_links SET link_type=\'merged\', confirmed_by=?
                 WHERE incident_id=? AND linked_incident_id=?'
            )->execute([$dispatcherId, $newer, $older]);

            $database->prepare(
                'INSERT INTO incident_status_history (incident_id, from_status, to_status, changed_by, note)
                 SELECT ?, status, status, ?, \'Report linked to an existing incident\' FROM incidents WHERE id=?'
            )->execute([$newer, $dispatcherId, $newer]);

            $database->commit();
        } catch (\Throwable $exception) {
            $database->rollBack();
            throw $exception;
        }
    }
}
