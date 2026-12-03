<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use SagipAlert\Core\Database;

$database = Database::connection();
$checks = [];

$checks['database_connection'] = (bool) $database->query('SELECT 1')->fetchColumn();
$checks['barangay_seed'] = (int) $database->query('SELECT COUNT(*) FROM barangays')->fetchColumn() >= 18;
$checks['responder_seed'] = (int) $database->query('SELECT COUNT(*) FROM responder_units')->fetchColumn() >= 1;
$checks['users_seed'] = (int) $database->query('SELECT COUNT(*) FROM users')->fetchColumn() >= 4;
$checks['audit_chain_intact'] = $database->query('SELECT verify_audit_chain()')->fetchColumn() === null;

$failed = false;
foreach ($checks as $name => $passed) {
    echo ($passed ? 'PASS' : 'FAIL') . ': ' . $name . PHP_EOL;
    if (!$passed) {
        $failed = true;
    }
}

exit($failed ? 1 : 0);
