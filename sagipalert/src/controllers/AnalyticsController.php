<?php

namespace SagipAlert\Controllers;

use SagipAlert\Core\Database;
use SagipAlert\Core\Response;
use SagipAlert\Middleware\Auth;

final class AnalyticsController
{
    public static function dashboard(): void
    {
        Auth::requireRole(['dispatcher', 'admin']);
        $database = Database::connection();

        $counts = $database->query(
            'SELECT COUNT(*) AS total,
                    COUNT(*) FILTER (WHERE status NOT IN (\'resolved\',\'closed\',\'rejected\')) AS active,
                    COUNT(*) FILTER (WHERE status=\'resolved\') AS resolved,
                    COUNT(*) FILTER (WHERE priority=\'critical\') AS critical
             FROM incidents'
        )->fetch();

        $byType = $database->query(
            'SELECT type, COUNT(*) AS count FROM incidents GROUP BY type ORDER BY count DESC'
        )->fetchAll();

        $byBarangay = $database->query(
            'SELECT COALESCE(b.name, \'Unassigned\') AS barangay, COUNT(*) AS count
             FROM incidents i LEFT JOIN barangays b ON b.id=i.barangay_id
             GROUP BY b.name ORDER BY count DESC'
        )->fetchAll();

        $responseTime = $database->query(
            'SELECT COALESCE(ROUND(AVG(EXTRACT(EPOCH FROM (a.responded_at-i.created_at)))/60, 1),0) AS avg_accept_minutes,
                    COALESCE(ROUND(AVG(EXTRACT(EPOCH FROM (i.resolved_at-i.created_at)))/60, 1),0) AS avg_resolution_minutes
             FROM incidents i LEFT JOIN assignments a ON a.incident_id=i.id AND a.status=\'completed\''
        )->fetch();

        $declines = $database->query(
            'SELECT COUNT(*) FILTER (WHERE status=\'declined\') AS declined,
                    COUNT(*) AS total_assignments,
                    CASE WHEN COUNT(*)=0 THEN 0 ELSE ROUND(COUNT(*) FILTER (WHERE status=\'declined\')::numeric*100/COUNT(*),1) END AS decline_rate
             FROM assignments'
        )->fetch();

        $workload = $database->query(
            'SELECT ru.name AS unit_name, COUNT(a.id) AS assignments,
                    COUNT(a.id) FILTER (WHERE a.status=\'completed\') AS completed,
                    COUNT(a.id) FILTER (WHERE a.status=\'declined\') AS declined
             FROM responder_units ru
             LEFT JOIN assignments a ON a.unit_id=ru.id
             GROUP BY ru.id, ru.name ORDER BY assignments DESC'
        )->fetchAll();

        $heatmap = $database->query(
            'SELECT lat, lng, type, COUNT(*) AS weight
             FROM incidents WHERE lat IS NOT NULL AND lng IS NOT NULL
             GROUP BY lat, lng, type ORDER BY weight DESC'
        )->fetchAll();

        Response::json([
            'counts' => $counts,
            'by_type' => $byType,
            'by_barangay' => $byBarangay,
            'response_time' => $responseTime,
            'declines' => $declines,
            'unit_workload' => $workload,
            'heatmap' => $heatmap,
        ]);
    }

    public static function report(): void
    {
        Auth::requireRole(['dispatcher', 'admin']);
        $query = self::queryParams();
        $database = Database::connection();
        $conditions = [];
        $parameters = [];

        if (!empty($query['from'])) { $conditions[]='i.created_at >= ?::timestamptz'; $parameters[]=$query['from']; }
        if (!empty($query['to'])) { $conditions[]='i.created_at < (?::timestamptz + INTERVAL \'1 day\')'; $parameters[]=$query['to']; }
        if (in_array($query['type'] ?? null, ['vehicular','fire','medical','disaster','other'], true)) { $conditions[]='i.type=?'; $parameters[]=$query['type']; }
        if (in_array($query['status'] ?? null, ['reported','needs_info','verified','rejected','dispatched','accepted','en_route','on_scene','resolved','closed'], true)) { $conditions[]='i.status=?'; $parameters[]=$query['status']; }
        $where = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';

        $statement = $database->prepare(
            'SELECT i.code, i.type, i.status, i.priority, i.severity,
                    COALESCE(b.name, \'Unassigned\') AS barangay,
                    i.created_at, i.resolved_at,
                    ROUND(EXTRACT(EPOCH FROM (COALESCE(i.resolved_at, now())-i.created_at))/60,1) AS resolution_minutes,
                    f.rating, f.comment
             FROM incidents i
             LEFT JOIN barangays b ON b.id=i.barangay_id
             LEFT JOIN feedback f ON f.incident_id=i.id
             ' . $where . ' ORDER BY i.created_at DESC'
        );
        $statement->execute($parameters);
        $rows = $statement->fetchAll();

        $format = strtolower((string) ($query['format'] ?? 'json'));
        if ($format === 'csv') {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="sagipalert-report.csv"');
            $out = fopen('php://output', 'w');
            if ($rows) {
                fputcsv($out, array_keys($rows[0]), ',', '"', '\\');
                foreach ($rows as $row) {
                    fputcsv($out, $row, ',', '"', '\\');
                }
            }
            fclose($out);
            exit;
        }
        if ($format === 'pdf') {
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="sagipalert-report.pdf"');
            echo self::pdfDocument('SagipAlert Incident Summary Report', $rows);
            exit;
        }

        Response::json(['report' => $rows]);
    }

    public static function auditTrail(): void
    {
        Auth::requireRole('admin');
        $database = Database::connection();
        $rows = $database->query(
            'SELECT id, user_id, actor_role, action, entity, entity_id, ip, detail, created_at
             FROM audit_logs ORDER BY id DESC LIMIT 500'
        )->fetchAll();
        Response::json(['audit_logs' => $rows]);
    }

    private static function queryParams(): array
    {
        $query = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY);
        parse_str($query ?: '', $parameters);
        return $parameters;
    }

    private static function printableHtml(string $title, array $rows): string
    {
        $html = '<!doctype html><html><head><meta charset="utf-8"><title>' . htmlspecialchars($title) . '</title>';
        $html .= '<style>body{font-family:Arial,sans-serif;font-size:12px}table{border-collapse:collapse;width:100%}th,td{border:1px solid #777;padding:5px}th{background:#eee}@media print{button{display:none}}</style></head><body>';
        $html .= '<button onclick="window.print()">Print / Save as PDF</button><h1>' . htmlspecialchars($title) . '</h1><table><thead><tr>';
        if ($rows) {
            foreach (array_keys($rows[0]) as $column) {
                $html .= '<th>' . htmlspecialchars((string) $column) . '</th>';
            }
            $html .= '</tr></thead><tbody>';
            foreach ($rows as $row) {
                $html .= '<tr>';
                foreach ($row as $value) {
                    $html .= '<td>' . htmlspecialchars((string) $value) . '</td>';
                }
                $html .= '</tr>';
            }
            $html .= '</tbody>';
        } else {
            $html .= '</tr></thead><tbody><tr><td>No records found</td></tr></tbody>';
        }
        return $html . '</table></body></html>';
    }

    private static function pdfDocument(string $title, array $rows): string
    {
        $pdfLines = [self::pdfText($title)];
        if (!$rows) {
            $pdfLines[] = self::pdfText('No incident records found.');
        } else {
            foreach ($rows as $index => $row) {
                $parts = [];
                foreach ($row as $key => $value) {
                    $parts[] = (string) $key . ': ' . (string) $value;
                }
                $pdfLines[] = self::pdfText(($index + 1) . '. ' . implode(' | ', $parts));
                if ($index >= 44) {
                    $pdfLines[] = self::pdfText('Additional rows omitted in this PDF preview. Export CSV for the full data set.');
                    break;
                }
            }
        }

        $content = "BT\n/F1 11 Tf\n50 780 Td\n18 TL\n";
        foreach ($pdfLines as $index => $line) {
            $content .= ($index === 0 ? '' : 'T* ') . '(' . $line . ') Tj\n';
        }
        $content .= "ET\n";

        $objects = [];
        $objects[] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[] = '<< /Type /Pages /Kids [4 0 R] /Count 1 >>';
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R >> >> /Contents 5 0 R >>';
        $objects[] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "endstream";

        $pdf = "%PDF-1.4\n%SagipAlert\n";
        $offsets = [0];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1) . " 0 obj\n" . $object . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        foreach ($offsets as $index => $offset) {
            if ($index === 0) continue;
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF";
        return $pdf;
    }

    private static function pdfText(string $text): string
    {
        $text = preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }
}
