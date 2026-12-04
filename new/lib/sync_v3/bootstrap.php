<?php
declare(strict_types=1);

// Shared CLI entry bootstrap. Reuse the existing secret loader unchanged.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
if (PHP_VERSION_ID < 70400) throw new RuntimeException('Sync V3 requiere PHP >= 7.4');
require_once dirname(__DIR__, 2) . '/bootstrap_env.php';
require_once __DIR__ . '/http_client.php';
require_once __DIR__ . '/capisoft_client.php';
require_once __DIR__ . '/ghl_client.php';
require_once __DIR__ . '/request_budget.php';
require_once __DIR__ . '/partition.php';
require_once __DIR__ . '/identity_resolver.php';
require_once __DIR__ . '/checkpoint.php';
require_once __DIR__ . '/persistence.php';
require_once __DIR__ . '/metrics.php';
require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/change_executor.php';
require_once __DIR__ . '/stage_sync.php';
require_once __DIR__ . '/terminal_sync.php';
require_once __DIR__ . '/priority_coordinator.php';
require_once __DIR__ . '/lane_runner.php';
require_once __DIR__ . '/sync_runner.php';
