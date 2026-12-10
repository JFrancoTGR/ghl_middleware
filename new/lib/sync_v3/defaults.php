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
    // Complete roster for the current CDMX location; never infer from active jobs.
    'adaptive_project_roster' => [1,2,5,12,13,19],
    'runner' => ['admission_wait_ms'=>30000,'retry_seconds'=>60,'review_retry_seconds'=>300],
    // Provisional local ceiling, not a claim about GHL's contractual quota.
    'coordination' => ['window_limit'=>60,'window_seconds'=>60,'cooldown_fallback_seconds'=>60,'deadline_seconds'=>180,'min_request_interval_ms'=>250,
        // Local QA opt-in; enable for ALL runners in a location together.
        'demand_aware_admission'=>false,
        // B1 opt-in, milliseconds. Zero preserves the legacy admission loop.
        'priority_admission_wait_ms'=>0,
        // B2a opt-in: at most one Historical pre-record pause per lane.
        'boundary_priority_wait_ms'=>0,
        // B2b.2: opt-in snapshot handoff, no in-run refresh/readmission yet.
        'snapshot_handoff_enabled'=>false,
        // B2b.3: at most one in-run snapshot refresh; zero keeps B2b.2.
        'snapshot_refresh_wait_ms'=>0,
        // B3: allow P4 to seek service after a safe local P3 deferral.
        'historical_lane_independence'=>false,
        // C3b: observational memory; requires the certified readiness probe.
        'service_memory_enabled'=>false,
        // Adaptive runtime remains OFF; explicit CLI opt-in and offline provisioning required.
        'adaptive_priority_enabled'=>false,
        'adaptive_priority_thresholds'=>['stage_daily'=>300,'terminal_daily'=>300,'stage_historical'=>900,'terminal_historical'=>1200],
        'adaptive_max_promoted_grants'=>2,
        'adaptive_max_promoted_requests'=>10,
        'adaptive_requests_per_promotion'=>5,
        'adaptive_cooldown_enabled'=>true,'adaptive_burst_enabled'=>true,'burst_slow_threshold_pct'=>50,'burst_pause_threshold_pct'=>20,'burst_slow_interval_ms'=>500],
];
