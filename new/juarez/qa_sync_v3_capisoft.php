<?php
declare(strict_types=1);
// Read-only QA: one CAPISoft GET, no GHL and no persistence.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
try {
    require_once dirname(__DIR__) . '/lib/sync_v3/bootstrap.php';
    $config = require __DIR__ . '/sync_v3_config.php';
    $client = new SyncV3\CapisoftClient(new SyncV3\HttpClient(), env_required('CAPISOFT_TOKEN'));
    $now = new DateTimeImmutable('now', new DateTimeZone($config['timezone']));
    $response = $client->fetch($config['project_id']);
    $p = SyncV3\partition($response['rows'], $config, $now);
    echo json_encode(['ok' => true, 'project_id' => $config['project_id'], 'today' => $p['today'],
        'since_date' => $config['since_date'], 'http' => $response['status'], 'bytes' => $response['bytes'],
        'elapsed_ms' => $response['elapsed_ms'], 'stats' => $p['stats'],
        'counts' => array_map('count', $p['groups']), 'ghl_requests' => 0], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'QA_ERROR ' . ($e instanceof SyncV3\ApiFailure ? $e->getMessage() : get_class($e)) . PHP_EOL);
    exit(1);
}
