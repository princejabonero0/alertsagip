<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use SagipAlert\Core\Database;

try {
    $database = Database::connection();
    $database->query('SELECT 1')->fetchColumn();
    echo "SagipAlert database: OK\n";

    $tables = ['users', 'incidents', 'reports', 'assignments', 'location_updates', 'audit_logs'];
    foreach ($tables as $table) {
        $statement = $database->prepare('SELECT COUNT(*) FROM ' . $table);
        $statement->execute();
        echo $table . ': ' . $statement->fetchColumn() . " row(s)\n";
    }

    $audit = $database->query('SELECT verify_audit_chain()')->fetchColumn();
    echo $audit === null ? "Audit chain: OK\n" : "Audit chain: INVALID at row {$audit}\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'SagipAlert database: FAILED - ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
