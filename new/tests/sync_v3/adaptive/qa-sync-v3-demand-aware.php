<?php
declare(strict_types=1);

// Local, isolated QA. All HTTP transports are injected; no live credentials,
// network calls, production paths, or actual GHL/CAPISoft data are used.
// Usage: php qa-sync-v3-demand-aware.php <absolute repository root>
if (PHP_SAPI !== 'cli' || $argc !== 2) {
    fwrite(STDERR, "Usage: php qa-sync-v3-demand-aware.php <repo-root>\n");
    exit(2);
}
$repo = realpath($argv[1]);
if ($repo === false || !is_file($repo.'/new/lib/sync_v3/sync_runner.php')) {
    fwrite(STDERR, "Invalid repository root\n");
    exit(2);
}
require_once $repo.'/new/lib/sync_v3/sync_runner.php';

use SyncV3\PriorityCoordinator;
use SyncV3\Checkpoint;
use SyncV3\CheckpointStore;
use SyncV3\LaneRunner;
use SyncV3\SyncRunner;
use SyncV3\CapisoftClient;
use SyncV3\HttpClient;
use SyncV3\ApiFailure;

$assertions = 0;
function check(bool $condition, string $label): void
{
    global $assertions;
    if (!$condition) throw new RuntimeException($label);
    ++$assertions;
    echo "PASS | $label\n";
}
function expectDecision(array $result, string $decision, string $label): void
{
    check(($result['decision'] ?? null) === $decision,
        $label.' [actual: '.($result['decision'] ?? 'missing').']');
}
function sandbox(string $root, string $name): string
{
    $path = $root.DIRECTORY_SEPARATOR.$name;
    if (!mkdir($path, 0700, true)) throw new RuntimeException('mkdir failed');
    return $path;
}
function cleanup(string $path): void
{
    if (is_link($path) || !is_dir($path)) {
        if (file_exists($path) || is_link($path)) unlink($path);
        return;
    }
    foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $file) {
        cleanup($file->getPathname());
    }
    rmdir($path);
}
function mockCapi(array $rows): CapisoftClient
{
    return new CapisoftClient(new HttpClient(static function(string $method, string $url) use ($rows): array {
        if ($method !== 'GET' || strpos($url, 'proyecto_id=2&pagina=1&por_pagina=400') === false) {
            throw new RuntimeException('unexpected CAPISoft mock request');
        }
        return ['status'=>200, 'body'=>json_encode([
            'error'=>false, 'data'=>$rows,
            'paginacion'=>['pagina'=>1,'por_pagina'=>400,'total'=>count($rows),'total_paginas'=>1]
        ], JSON_THROW_ON_ERROR)];
    }), 'mock-capi-token');
}

umask(0077);
$root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'sync-v3-demand-qa-'.bin2hex(random_bytes(12));
if (!mkdir($root,0700)) throw new RuntimeException('Cannot create private QA sandbox');
$live = [];
$rc = 0;
$now = new DateTimeImmutable('2026-12-09T12:00:00-06:00');
$ts = $now->getTimestamp();
$wall = static function() use ($ts): int { return $ts; };
$clock = static function() use ($now): DateTimeImmutable { return $now; };
$cfg = require $repo.'/new/lib/sync_v3/defaults.php';
$policy = $cfg['coordination'];
$policy['min_request_interval_ms'] = 0;
$policy['demand_aware_admission'] = true;
$legacy = $policy;
$legacy['demand_aware_admission'] = false;

// Close all handles before removing only the randomly generated QA sandbox.
try {
    echo "========== A1 | COORDINATOR COMPATIBILITY ==========\n";
    $dir = sandbox($root,'legacy');
    $d = $live[] = new PriorityCoordinator($dir,'qa-location',1,'daily',$legacy,$wall);
    $h = $live[] = new PriorityCoordinator($dir,'qa-location',2,'historical',$legacy,$wall);
    check($d->start() && $h->start(),'legacy groups start');
    $g = $h->enterLane('stage_historical');
    expectDecision($g,'priority_yield','legacy idle Daily group still has P2 intent');
    check(($g['yield_to']??null)===2,'legacy yields to P2');
    $h->close(); $d->close();

    echo "\n========== A2 | READY INTENTS AND API LOCK ==========\n";
    $dir = sandbox($root,'aware');
    $d = $live[] = new PriorityCoordinator($dir,'qa-location',1,'daily',$policy,$wall);
    $dup = $live[] = new PriorityCoordinator($dir,'qa-location',1,'daily',$policy,$wall);
    $h = $live[] = new PriorityCoordinator($dir,'qa-location',2,'historical',$policy,$wall);
    check($d->start() && $h->start(),'demand-aware groups start');
    check(!$dup->start(),'duplicate group is excluded');
    expectDecision($h->enterLane('stage_historical'),'admitted','discovering Daily does not block ready P3');
    $budget = $h->budget(17);
    $budget->reserve(); // Local quota reservation only; no HTTP request.
    check($budget->used()===1,'P3 can reserve shared quota');
    expectDecision($d->enterLane('stage_daily'),'lock_busy','ready P1 publishes intent without taking held API lock');
    $g = $h->gate();
    expectDecision($g,'priority_yield','P3 yields when real P1 arrives');
    check(($g['yield_to']??null)===1,'yield target is P1');
    check(!$h->mayContinue(),'engine observes real P1 intent');
    try {
        $budget->reserve();
        throw new RuntimeException('reservation unexpectedly succeeded');
    } catch (ApiFailure $e) {
        check($e->reason==='priority_yield' && $budget->used()===1,'yield does not consume additional quota');
    }
    $h->leaveLane();
    expectDecision($d->enterLane('stage_daily'),'admitted','ready Daily is admitted after safe release');
    $db = $d->budget(20);
    $db->reserve();
    check($db->used()===1,'P1 can reserve shared quota');
    $d->leaveLane();
    expectDecision($h->enterLane('terminal_historical'),'admitted','idle Daily group no longer blocks P4');
    expectDecision($d->enterLane('terminal_daily'),'lock_busy','ready P2 announces real terminal demand');
    $g = $h->gate();
    expectDecision($g,'priority_yield','P4 still yields to real P2');
    check(($g['yield_to']??null)===2,'real P2 is identified as yield target');
    $h->leaveLane();
    expectDecision($d->enterLane('terminal_daily'),'admitted','P2 admitted after P4 release');
    $d->leaveLane();
    $h->close(); $d->close(); $dup->close();
    $quota = json_decode(file_get_contents($dir.'/location-'.hash('sha256','qa-location').'/quota.json'),true,512,JSON_THROW_ON_ERROR);
    check(count($quota['requests'])===2,'shared quota counted exactly two reservations');

    echo "\n========== A3 | READINESS AND RETRY DUE ==========\n";
    $stateDir = sandbox($root,'readiness');
    $store = new CheckpointStore($stateDir,2,'stage_historical','dry_run');
    $row = ['id'=>7,'proyecto_id'=>2,'created_at'=>'2026-12-08 11:00:00','etapa_id'=>16];
    $day = '2026-12-09';
    check(!LaneRunner::hasRunnableWork($store,[],$day,$ts,30),'empty universe is not runnable');
    check(LaneRunner::hasRunnableWork($store,[$row],$day,$ts,30),'new candidate is runnable');
    $s = Checkpoint::beginDay($store->load(),$day);
    $s = Checkpoint::record($s,$row,'pending','identity_conflict',$ts+300);
    $s = $store->save($s,$s['revision']);
    $before = hash_file('sha256',$store->path());
    check(!LaneRunner::hasRunnableWork($store,[$row],$day,$ts,30),'future retry does not announce demand');
    check(LaneRunner::hasRunnableWork($store,[$row],$day,$ts+300,30),'retry becomes runnable exactly at retry_at');
    check(!LaneRunner::hasRunnableWork($store,[],$day,$ts+300,30),'unclassified pending is not runnable');
    check(hash_file('sha256',$store->path())===$before,'readiness probe does not change checkpoint');
    $s = Checkpoint::resolvePending($s,7);
    $s = $store->save($s,$s['revision']);
    check(!LaneRunner::hasRunnableWork($store,[$row],$day,$ts,30),'already traversed row is not runnable in current pass');
    $other = ['id'=>6,'proyecto_id'=>2,'created_at'=>'2026-12-08 10:00:00','etapa_id'=>16];
    check(LaneRunner::hasRunnableWork($store,[$row,$other],$day,$ts,30),'row below cursor is runnable');

    echo "\n========== A4 | RUNNER WITH MOCK TRANSPORTS ==========\n";
    $runtime = sandbox($root,'runner');
    $coordDir = sandbox($runtime,'coordination');
    // Use a synthetic configuration, not a production project file.
    $cfg['coordination']=$policy;
    $cfg['runner']['admission_wait_ms']=100;
    $cfg['project_id']=2;
    $cfg['ghl_location_id']='qa-location';
    $cfg['ghl_pipeline_id']='qa-pipeline';
    $cfg['stage_map']=[16=>'qa-stage'];
    $cfg['terminal_map']=[19=>'won'];
    $calls=0;
    $neverGhl = new HttpClient(static function() use (&$calls): array {
        ++$calls;
        throw new RuntimeException('unexpected GHL mock request');
    });
    $block = $live[] = new PriorityCoordinator($coordDir,'qa-location',1,'daily',$policy,$wall);
    check($block->start(),'competing Daily starts');
    expectDecision($block->enterLane('stage_daily'),'admitted','competing P1 holds API lock');
    $runner = new SyncRunner($cfg,$runtime,mockCapi([]),$neverGhl,'mock-ghl-token',$clock);
    $out = $runner->run('historical','dry_run');
    check(($out['ok']??false)===true && $out['stop_reason']==='completed','empty Historical does not compete even with P1 holding API lock');
    check(($out['capisoft_fetches']??0)===1,'one mock CAPISoft snapshot');
    check(count($out['lanes']??[])===2,'both empty lanes are logged');
    foreach (['stage_historical','terminal_historical'] as $lane) {
        $m=$out['lanes'][$lane]??[];
        check(($m['stop_reason']??null)==='no_eligible_records' && ($m['ghl_requests']??-1)===0 && ($m['priority_yields']??-1)===0,
            "$lane closes without API or yield");
    }
    check($calls===0,'no GHL transport calls for idle lanes');

    // A real candidate must still respect the higher-priority ready lane.
    $runner = new SyncRunner($cfg,$runtime,mockCapi([$row]),$neverGhl,'mock-ghl-token',$clock);
    $out = $runner->run('historical','dry_run');
    check(($out['stop_reason']??null)==='priority_yield','runnable P3 still respects P1');
    check(($out['lanes']['stage_historical']['eligible_records']??null)===1,'runnable row remains visible');
    check(($out['lanes']['stage_historical']['ghl_requests']??-1)===0,'blocked P3 never touches GHL');
    check(!isset($out['lanes']['terminal_historical']),'A preserves existing abort-group semantics');
    $block->close();

    // A non-empty eligible universe can still be idle when retry is not due.
    $pendingStore = new CheckpointStore($runtime.'/state',2,'stage_historical','dry_run');
    $s = Checkpoint::beginDay($pendingStore->load(),$day);
    $s = Checkpoint::record($s,$row,'pending','identity_conflict',$ts+300);
    $s = $pendingStore->save($s,$s['revision']);
    $block2 = $live[] = new PriorityCoordinator($coordDir,'qa-location',1,'daily',$policy,$wall);
    check($block2->start(),'second competing Daily starts');
    expectDecision($block2->enterLane('stage_daily'),'admitted','second P1 holds API lock');
    $runner = new SyncRunner($cfg,$runtime,mockCapi([$row]),$neverGhl,'mock-ghl-token',$clock);
    $out = $runner->run('historical','dry_run');
    $m = $out['lanes']['stage_historical']??[];
    check(($out['ok']??false)===true && ($out['stop_reason']??null)==='completed','future pending retry does not compete for API');
    // The legacy bookkeeping may finish the current traversal while retaining pending.
    check(in_array($m['stop_reason']??null,['pending_only','cycle_complete'],true),'idle pending lane preserves cycle/pending stop semantics');
    check(($m['eligible_records']??null)===1 && ($m['pending_records']??null)===1 && ($m['ghl_requests']??-1)===0,'pending preserved, no GHL consumed');
    check(($m['priority_yields']??-1)===0,'idle pending did not yield');
    check($calls===0,'no GHL transport calls in any runner test');
    $block2->close();
    echo "\n========== DEMAND-AWARE QA SUMMARY ==========\n";
    echo "Assertions passed: $assertions\nRESULT: PASS\n";
} catch (Throwable $e) {
    fwrite(STDERR,"FAIL | ".$e->getMessage()."\nAssertions passed: $assertions\nRESULT: FAIL\n");
    $rc=1;
} finally {
    foreach (array_reverse($live) as $coordinator) $coordinator->close();
    cleanup($root);
}
exit($rc);
