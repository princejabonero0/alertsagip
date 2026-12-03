<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use SagipAlert\Core\Database;

$database = Database::connection();
$required = [
    'phone_mask_days',
    'location_purge_days',
    'assign_timeout_sec',
    'dup_radius_m',
    'dup_window_min',
];

$failed = false;
foreach ($required as $key) {
    $statement = $database->prepare('SELECT COUNT(*) FROM retention_settings WHERE key=? AND value_int >= 0');
    $statement->execute([$key]);
    $passed = (int) $statement->fetchColumn() === 1;
    echo ($passed ? 'PASS' : 'FAIL') . ': retention setting ' . $key . PHP_EOL;
    $failed = $failed || !$passed;
}

exit($failed ? 1 : 0);
