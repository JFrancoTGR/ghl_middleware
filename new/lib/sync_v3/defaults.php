<?php
declare(strict_types=1);

// Common V3 defaults for all projects and both synchronization engines.
$defaultSinceDate = '2026-01-01';
return [
    'since_date' => $defaultSinceDate,
    'timezone' => 'America/Mexico_City',
    'budgets' => ['stage_daily' => 20, 'terminal_daily' => 20, 'stage_historical' => 17, 'terminal_historical' => 12],
    'batch_size' => 30,
    // Live writes remain disabled until mapping/API/Hostinger QA is accepted.
    'productive_enabled' => false,
    'runner' => ['admission_wait_ms'=>3000,'retry_seconds'=>60,'review_retry_seconds'=>300],
    // Provisional local ceiling, not a claim about GHL's contractual quota.
    'coordination' => ['window_limit'=>60,'window_seconds'=>60,'cooldown_fallback_seconds'=>60,'deadline_seconds'=>180],
];
