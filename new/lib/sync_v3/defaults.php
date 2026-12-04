<?php
declare(strict_types=1);

// Common V3 defaults for all projects and both synchronization engines.
$defaultSinceDate = '2026-01-01';
return [
    'since_date' => $defaultSinceDate,
    'timezone' => 'America/Mexico_City',
    'budgets' => ['stage_daily' => 20, 'terminal_daily' => 20, 'stage_historical' => 15, 'terminal_historical' => 10],
    'batch_size' => 30,
];
