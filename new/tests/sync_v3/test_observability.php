<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once dirname(__DIR__,2) . '/lib/sync_v3/logger.php';
use SyncV3\{JsonlLogger,RunMetrics,RequestBudget};

function check(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException('FAIL ' . $label);
    echo 'PASS ' . $label . PHP_EOL;
}
function fails(callable $fn,string $reason): void {
    try { $fn(); } catch (Throwable $e) { check($e->getMessage() === $reason,$reason); return; }
    throw new RuntimeException('FAIL expected ' . $reason);
}
function entries(string $path): array {
    $lines = file($path,FILE_IGNORE_NEW_LINES);
    if ($lines === false) throw new RuntimeException('fixture_read_failed');
    return array_map(static function($line) { return json_decode($line,true,512,JSON_THROW_ON_ERROR); },$lines);
}
function cleanup(string $path): void {
    if (!is_dir($path)) { @unlink($path); return; }
    foreach (new FilesystemIterator($path) as $f) cleanup($f->getPathname());
    rmdir($path);
}
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sync-v3-logs-' . bin2hex(random_bytes(8));
if (!mkdir($root,0700)) throw new RuntimeException('fixture_mkdir_failed');
try {
    $tick = 1000000000;
    $monotonic = static function() use (&$tick): int { return $tick; };
    $m = new RunMetrics('productive',20,$monotonic);
    $empty = $m->summary();
    check($empty['capisoft_records']===null && $empty['eligible_records']===null && $empty['pending_records']===null,'unmeasured values remain null');
    check($empty['ghl_requests_per_record']===null && $empty['first_seen_to_synced_avg_ms']===null,'no invented rates or latency');
    $m->setFetch(str_repeat('a',32),1846,1369,4035436);
    $m->setEligible(9);
    $m->increment('records_processed',9); $m->increment('already_aligned',7);
    $m->increment('changes_detected',2); $m->increment('changes_applied',2); $m->increment('writes_succeeded',4);
    $budget = new RequestBudget(20);
    for ($i=0;$i<18;$i++) $budget->reserve();
    $m->captureBudget($budget);
    $m->setPending(2,300); $m->setCycleDuration(180000);
    $m->observeSyncLatency(500); $m->observeSyncLatency(1500);
    $tick += 2840000000;
    $s = $m->summary();
    check($s['runtime_ms']===2840,'monotonic elapsed time');
    check($s['ghl_requests']===18 && $s['ghl_budget_utilization_pct']===90.0 && $s['ghl_requests_per_record']===2.0,'actual budget and per-record rate');
    check($s['changes_applied']===2 && $s['writes_succeeded']===4,'record changes distinct from HTTP writes');
    check($s['pending_records']===2 && $s['oldest_pending_age_seconds']===300 && $s['cycle_duration_ms']===180000,'explicit pending age and cycle duration');
    check($s['first_seen_to_synced_samples']===2 && $s['first_seen_to_synced_sum_ms']===2000 && $s['first_seen_to_synced_avg_ms']===1000.0 && $s['first_seen_to_synced_max_ms']===1500,'observed latency aggregates');
    fails(static function() use ($m) { $m->increment('arbitrary_field'); },'invalid_metric_counter');
    fails(static function() use ($m) { $m->increment('records_processed',-1); },'invalid_metric_counter');
    fails(static function() use ($m) { $m->captureBudget(new RequestBudget(10)); },'invalid_budget_metrics');
    fails(static function() use ($m) { $m->setFetch(str_repeat('a',32),0,0,0); },'fetch_already_recorded');
    $bad = new RunMetrics('productive',0); $bad->increment('changes_applied');
    fails(static function() use ($bad) { $bad->summary(); },'inconsistent_record_metrics');
    $dry = new RunMetrics('dry_run',0); $dry->increment('dry_run_planned');
    check($dry->summary()['ghl_budget_utilization_pct']===null && $dry->summary()['changes_applied']===0,'zero budget and dry-run separation');
    fails(static function() use ($dry) { $dry->increment('writes_succeeded'); },'dry_run_write_metric');
    fails(static function() use ($dry) { $dry->observeSyncLatency(1); },'invalid_sync_latency');
    $now = new DateTimeImmutable('2026-12-04T13:00:00.123-06:00');
    $clock = static function() use (&$now): DateTimeImmutable { return $now; };
    $log = new JsonlLogger($root,1,'stage_daily','productive','normal',$clock);
    fails(static function() use ($log) { $log->decision(1,'resolved'); },'log_run_not_active');
    $log->start();
    $log->decision(1,'resolved'); $log->decision(1,'already_aligned');
    $log->decision(2,'identity_conflict'); $log->error('rate_limited',3,429);
    fails(static function() use ($log) { $log->error('secret@example.invalid'); },'invalid_log_code');
    fails(static function() use ($log) { $log->decision(3,'raw-body-with-secret'); },'invalid_log_code');
    fails(static function() use ($log) { $log->end(new RunMetrics('dry_run',0),'completed'); },'log_metrics_mode_mismatch');
    $log->end($m,'cycle_complete');
    fails(static function() use ($log,$m) { $log->end($m,'completed'); },'log_run_not_active');
    $path = $root . '/productive/project-1/stage_daily-2026-12-04.jsonl';
    $rows = entries($path);
    check(array_column($rows,'event')===['RUN_START','RECORD_DECISION','RUN_ERROR','RUN_END'],'normal mode suppresses routine decisions only');
    check(count(array_unique(array_column($rows,'run_id')))===1 && $rows[0]['run_id']===$log->runId() && $rows[0]['priority']===1,'run correlation and priority');
    check($rows[0]['ts']==='2026-12-04T19:00:00.123Z','explicit UTC timestamp');
    check($rows[3]['ghl_requests']===18 && $rows[3]['stop_reason']==='cycle_complete','structured RUN_END');
    $raw = file_get_contents($path);
    check(strpos($raw,'secret@example.invalid')===false && strpos($raw,'raw-body-with-secret')===false,'arbitrary sensitive text rejected');
    $other = new JsonlLogger($root,1,'stage_daily','productive','debug',$clock);
    $other->start(); $other->decision(1,'already_aligned'); $other->end($m,'completed');
    $rows = entries($path);
    check(count($rows)===7 && $rows[5]['level']==='debug' && $rows[4]['run_id']!==$log->runId(),'debug and append preserve previous run');
    $hist = new JsonlLogger($root,1,'terminal_historical','dry_run','normal',$clock);
    $hist->start(); $hist->priorityYield(1); $hist->end($dry,'priority_yield');
    $histRows = entries($root . '/dry_run/project-1/terminal_historical-2026-12-04.jsonl');
    check($histRows[0]['priority']===4 && $histRows[1]['to_priority']===1 && $histRows[2]['mode']==='dry_run','scope isolation and yield event');
    $roll = new JsonlLogger($root,2,'terminal_daily','productive','normal',$clock);
    $roll->start(); $now = $now->modify('+1 day'); $roll->end($m,'completed');
    $a = entries($root . '/productive/project-2/terminal_daily-2026-12-04.jsonl');
    $b = entries($root . '/productive/project-2/terminal_daily-2026-12-05.jsonl');
    check($a[0]['event']==='RUN_START' && $b[0]['event']==='RUN_END' && $a[0]['run_id']===$b[0]['run_id'],'UTC daily rollover retains run correlation');
    $now = $now->modify('-1 day');
    file_put_contents($path,'{"partial":',FILE_APPEND);
    $before = file_get_contents($path);
    $broken = new JsonlLogger($root,1,'stage_daily','productive','normal',$clock);
    fails(static function() use ($broken) { $broken->start(); },'log_incomplete_tail');
    check(file_get_contents($path)===$before,'incomplete tail is not overwritten');
    fails(static function() use ($root) { new JsonlLogger($root . '/missing',1,'stage_daily','productive'); },'log_root_must_exist');
} finally { cleanup($root); }
echo 'ALL OBSERVABILITY TESTS PASSED',PHP_EOL;
