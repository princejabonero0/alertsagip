<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use SagipAlert\Services\EscalationService;

$count = EscalationService::processAssignmentTimeouts();
echo "Processed {$count} assignment timeout(s).\n";
