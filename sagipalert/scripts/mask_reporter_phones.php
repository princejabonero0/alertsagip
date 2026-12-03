<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use SagipAlert\Core\Database;

$database = Database::connection();
$setting = $database->prepare("SELECT value_int FROM retention_settings WHERE key='phone_mask_days'");
$setting->execute();
$days = (int) ($setting->fetchColumn() ?: 90);

$statement = $database->prepare(
    'UPDATE reports SET reporter_phone=NULL, phone_masked_at=now()
     WHERE reporter_phone IS NOT NULL AND created_at < NOW() - (? * INTERVAL \'1 day\')'
);
$statement->execute([$days]);
echo 'Masked ' . $statement->rowCount() . " reporter phone(s) older than {$days} day(s).\n";
