<?php

declare(strict_types=1);

use SagipAlert\Core\Env;
use SagipAlert\Core\Database;

require dirname(__DIR__) . '/src/bootstrap.php';

$database = Database::connection();
$files = glob(dirname(__DIR__) . '/server/db/migrations/*.sql');
sort($files);

foreach ($files as $file) {
    echo "Applying " . basename($file) . "...\n";
    $sql = file_get_contents($file);
    if ($sql === false) {
        throw new RuntimeException('Unable to read migration: ' . $file);
    }
    $database->exec($sql);
}

echo "Migrations complete.\n";
