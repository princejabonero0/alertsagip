<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use SagipAlert\Core\Database;

$database = Database::connection();
$setting = $database->prepare("SELECT value_int FROM retention_settings WHERE key='location_purge_days'");
$setting->execute();
$days = (int) ($setting->fetchColumn() ?: 30);

$statement = $database->prepare('DELETE FROM location_updates WHERE received_at < NOW() - (? * INTERVAL \'1 day\')');
$statement->execute([$days]);
$count = $statement->rowCount();

echo "Purged {$count} location update(s) older than {$days} day(s).\n";
