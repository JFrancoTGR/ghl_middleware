<?php
declare(strict_types=1);
// Local only: real coordination/storage, fake HTTP, isolated temporary roots.
// A deterministic clock callback schedules a real Daily runner once Historical
// releases the snapshot. Separate-process and Hostinger load QA remain required.
if (PHP_SAPI!=='cli'||$argc!==2) exit(2);
$repo=realpath($argv[1]);if ($repo===false) exit(2);
require_once $repo.'/new/lib/sync_v3/sync_runner.php';
use SyncV3\SyncRunner;
use SyncV3\SnapshotHandoff;
use SyncV3\PriorityCoordinator;
use SyncV3\CheckpointStore;
use SyncV3\CapisoftClient;
use SyncV3\HttpClient;
use SyncV3\ApiFailure;
$n=0;$root=null;$live=[];$rc=0;
function check(bool $ok,string $label):void {global $n;if (!$ok) throw new RuntimeException($label);++$n;echo "PASS | $label\n";}
function dirFor(string $name):string {global $root;$p=$root.'/'.$name;if (!mkdir($p,0700,true)) throw new RuntimeException('qa_mkdir_failed');return $p;}
function rmTree(string $p):void {if (is_link($p)||!is_dir($p)) {if (file_exists($p)||is_link($p)) unlink($p);return;}foreach (new FilesystemIterator($p,FilesystemIterator::SKIP_DOTS) as $f) rmTree($f->getPathname());rmdir($p);}
function expectApi(callable $f,string $reason,string $label):void {try {$f();} catch(ApiFailure $e) {check($e->reason===$reason,$label);return;}throw new RuntimeException($label.' (no ApiFailure)');}
function expectLogic(callable $f,string $reason,string $label):void {try {$f();} catch(LogicException $e) {check($e->getMessage()===$reason,$label);return;}throw new RuntimeException($label.' (no LogicException)');}
function quotaCount(string $dir):int {return count(json_decode(file_get_contents($dir.'/location-'.hash('sha256','qa-location').'/quota.json'),true,512,JSON_THROW_ON_ERROR)['requests']);}
function coord(string $dir,int $p,string $g,array $policy,callable $wall,callable $mono):PriorityCoordinator {global $live;return $live[]=new PriorityCoordinator($dir,'qa-location',$p,$g,$policy,$wall,$mono);}
function direct(string $name,array $policy,string $kind):void {
    $dir=dirFor($name);$ns=0;$wall=static fn():int=>1796839200;$mono=static function()use(&$ns):int{return $ns;};
    $policy['min_request_interval_ms']=0;$policy['deadline_seconds']=2;
    $h=coord($dir,2,'historical',$policy,$wall,$mono);$daily=coord($dir,2,'daily',$policy,$wall,$mono);
    check($h->start(),"$name: group started");
    if ($kind==='pre-admission') {
        $h->suspendForSnapshot();
        check($h->enterLane('stage_historical')['decision']==='admitted',"$name: unissued lane can enter after suspension");
        $b=$h->budget(17);check($b->used()===0,"$name: initial budget issued only once");$h->close();$daily->close();return;
    }
    check($h->enterLane('stage_historical')['decision']==='admitted',"$name: original admission");
    $b=$h->budget(17);$b->reserve();$b->observeResponse(200,[]);$h->suspendForSnapshot();
    check($b->used()===1&&$b->remaining()===16,"$name: consumed budget preserved while suspended");
    expectApi(fn()=>$b->reserve(),'coordination_error',"$name: suspended budget cannot dispatch");
    expectLogic(fn()=>$h->enterLane('stage_historical'),'invalid_lane_admission',"$name: cannot mint a new epoch");
    $duplicate=coord($dir,2,'historical',$policy,$wall,$mono);check(!$duplicate->start(),"$name: group lock retained");$duplicate->close();
    check($daily->start()&&$daily->enterLane('stage_daily')['decision']==='admitted',"$name: Daily API lock available");
    $db=$daily->budget(20);$db->reserve();
    if ($kind==='cooldown') $db->markRateLimited('60');
    if ($kind==='recover') check($h->resumeSnapshot('stage_historical',static fn()=>true)['decision']==='priority_yield',"$name: active Daily keeps priority");
    $daily->close();
    if ($kind==='deadline') $ns=2000000000;
    $g=$h->resumeSnapshot('stage_historical',static fn()=>true);
    $expected=['recover'=>'admitted','cooldown'=>'cooldown_required','deadline'=>'deadline'][$kind];
    check($g['decision']===$expected,"$name: expected readmission decision");
    if ($kind==='recover') {
        check($h->resourceMetrics()->summary()['ghl_http_responses']===1,"$name: previous response metrics retained");
        $b->reserve();$b->observeResponse(200,[]);
        check($b->used()===2&&$b->remaining()===15,"$name: same budget usable after readmission");
        check(quotaCount($dir)===3,"$name: no shared quota refund");
        $h->leaveLane();expectApi(fn()=>$b->reserve(),'coordination_error',"$name: old budget invalid after lane ends");
        check($h->enterLane('terminal_historical')['decision']==='admitted',"$name: P4 admission still valid");
    } else {
        expectApi(fn()=>$b->reserve(),'coordination_error',"$name: failed readmission remains fail-closed");
        check($b->used()===1&&quotaCount($dir)===2,"$name: failed recovery uses no extra requests");
    }
    $h->close();
}
function row(int $id,bool $today=false,bool $terminal=false):array {
    return ['id'=>$id,'proyecto_id'=>2,'created_at'=>($today?'2026-12-09':'2026-12-08').' '.sprintf('%02d:00:00',$today?11:$id%24),
        'etapa_id'=>$terminal?19:16,'etapa'=>$terminal?'Vendido':'Asignado','emails'=>'qa-'.$id.'@example.invalid','responsable_id'=>7];
}
function envelope(array $rows):array {usort($rows,static fn($a,$b)=>$a['id']<=>$b['id']);return ['status'=>200,'body'=>json_encode(['error'=>false,'data'=>$rows,'paginacion'=>['pagina'=>1,'por_pagina'=>400,'total'=>count($rows),'total_paginas'=>1]],JSON_THROW_ON_ERROR)];}
function capi(callable $get):CapisoftClient {return new CapisoftClient(new HttpClient(static function(string $method,string $url)use($get):array {
    if ($method!=='GET'||strpos($url,'proyecto_id=2&pagina=1&por_pagina=400')===false) throw new RuntimeException('unexpected mock CAPISoft call');return $get();
}),'mock');}
function mockSearch(callable $onRequest):HttpClient {return new HttpClient(static function(string $method,string $url,array $headers,?string $body)use($onRequest):array {
    if ($method!=='POST'||strpos($url,'/contacts/search')===false) throw new RuntimeException('unexpected GHL call');
    $j=json_decode($body??'',true,512,JSON_THROW_ON_ERROR);$onRequest($j['filters'][0]['value']);
    return ['status'=>200,'body'=>'{"contacts":[],"total":0}'];
});}
function checkpoint(string $dir,string $lane):array {return (new CheckpointStore($dir.'/state',2,$lane,'dry_run'))->load();}
function logged(string $dir,string $lane):array {
    $events=[];foreach (glob($dir.'/logs/dry_run/project-2/'.$lane.'-*.jsonl')?:[] as $file) foreach(file($file,FILE_IGNORE_NEW_LINES) as $line) $events[]=json_decode($line,true,512,JSON_THROW_ON_ERROR);return $events;
}
function scenario(string $kind,array $cfg):void {
    global $live;$dir=dirFor('runner-'.$kind);$now=new DateTimeImmutable('2026-12-09T12:00:00-06:00');
    $waiter=null;$served=false;$dailyResult=null;$dailyCalls=0;$calls=[];$fetches=0;
    $initial=[row(7),row(8)];$fresh=[row(6),row(8)];
    $lane=$kind==='p4'?'terminal_historical':'stage_historical';
    if ($kind==='p4') {$initial=[row(7,false,true),row(8,false,true)];$fresh=[row(6,false,true),row(8,false,true)];}
    if ($kind==='budget') {$initial=$fresh=array_map(static fn($i)=>row($i),range(1,20));}
    if (in_array($kind,['batch','second-yield'],true)) {$initial=$fresh=[row(6),row(7),row(8)];}
    if ($kind==='batch') $cfg['batch_size']=2;
    if ($kind==='idle') $fresh=[row(8)];
    if ($kind==='migration') $fresh=[row(6),row(8,false,true)];
    if ($kind==='timeout') $cfg['coordination']['snapshot_refresh_wait_ms']=100;
    $announce=static function()use($dir,&$waiter):void {global $live;$waiter=$live[]=new SnapshotHandoff($dir,2,'daily');if (!$waiter->announceDailyWaiter()) throw new RuntimeException('waiter announcement failed');};
    $clock=static function()use(&$now,&$waiter,&$served,&$dailyResult,&$dailyCalls,$dir,$cfg,$kind,$fresh):DateTimeImmutable {
        // The real Daily runner executes only after Historical has released
        // the snapshot. Keep its clock independent to avoid recursive hooks.
        if (!$served&&$waiter!==null&&$kind!=='timeout'&&$waiter->tryAcquire()) {
            $waiter->close();$served=true;
            $fixed=$now;$dc=static fn():DateTimeImmutable=>$fixed;
            $source=array_merge($fresh,[row(100,true)]);
            $d=new SyncRunner($cfg,$dir,capi(static fn()=>envelope($source)),mockSearch(static function($email)use(&$dailyCalls){if ($email!=='qa-100@example.invalid') throw new RuntimeException('Daily consumed historical row');++$dailyCalls;}),'mock',$dc);
            $dailyResult=$d->run('daily','dry_run');
            if (!$dailyResult['ok']||$dailyResult['ghl_requests']!==1) throw new RuntimeException('Daily failed during suspension');
            $now=$kind==='day-change'?$now->modify('+1 day'):$now->modify('+2 seconds');
        }
        return $now;
    };
    $source=capi(static function()use(&$fetches,$kind,$initial,$fresh,$announce):array {
        ++$fetches;
        if ($fetches===1) {if ($kind==='pre-admission') $announce();return envelope($initial);}
        if ($fetches!==2) throw new RuntimeException('too many refreshes');
        if ($kind==='fetch-failure') return ['status'=>500,'body'=>'{}'];
        return envelope(array_merge($fresh,[row(100,true)]));
    });
    $ghl=mockSearch(static function($email)use(&$calls,$kind,$announce):void {
        $calls[]=$email;
        if (count($calls)===1&&$kind!=='pre-admission') $announce();
        if (count($calls)===2&&$kind==='second-yield') $announce();
    });
    $r=new SyncRunner($cfg,$dir,$source,$ghl,'mock',$clock);$out=$r->run('historical','dry_run');
    $m=$out['lanes'][$lane]??[];$s=checkpoint($dir,$lane);
    check(($m['snapshot_refresh_attempted']??0)===1,"$kind: one refresh attempted");
    check($out['ghl_requests']===count($calls),"$kind: exact historical GHL accounting");
    $events=logged($dir,$lane);$ends=array_values(array_filter($events,static fn($e)=>$e['event']==='RUN_END'));
    check(count($ends)===1&&$ends[0]['run_id']===($m['run_id']??null),"$kind: one RUN_END for the logical lane");
    if ($kind==='timeout') {
        check($out['ok']&&$out['stop_reason']==='snapshot_yield'&&$fetches===1,"$kind: bounded deferral without extra fetch");
        check(count($calls)===1&&($s['cursor']['id']??null)===8&&isset($s['pending']['2:8']),"$kind: original checkpoint intact");
        check(($m['snapshot_refresh_readmitted']??-1)===0,"$kind: no stale readmission");
    } elseif ($kind==='day-change') {
        check($served&&$dailyCalls===1&&$out['ok']&&$out['stop_reason']==='day_changed',"$kind: day change stops original invocation");
        check(count($calls)===1&&$fetches===1,"$kind: no stale API or refetch");
    } elseif ($kind==='fetch-failure') {
        check($served&&$dailyCalls===1&&!$out['ok']&&$out['stop_reason']==='capisoft_error',"$kind: failed refresh stops safely");
        check($fetches===2&&$out['capisoft_requests']===2&&($m['snapshot_refresh_requests']??0)===1,"$kind: failed CAPISoft attempt counted");
        check(count($calls)===1&&isset($s['pending']['2:8'])&&($m['snapshot_refresh_readmitted']??-1)===0,"$kind: no stale GHL processing");
    } else {
        check($served&&$dailyCalls===1&&$dailyResult['ok'],"$kind: actual Daily runner served while suspended");
        check($out['ok']&&$fetches===2&&$out['capisoft_fetches']===2&&$out['capisoft_requests']===2&&$out['capisoft_pages']===2,"$kind: one fresh CAPISoft snapshot and cumulative cost");
        check(($m['snapshot_refresh_fetch_id']??null)!==null&&$m['snapshot_refresh_fetch_id']!==$m['capisoft_fetch_id']&&$m['snapshot_refresh_requests']===1,"$kind: distinct fetch telemetry");
        check($m['ghl_budget']===($kind==='p4'?12:17),"$kind: original lane budget limit unchanged");
        if ($kind==='budget') {
            check(count($calls)===17&&$m['ghl_requests']===17&&$m['stop_reason']==='budget_exhausted',"$kind: cumulative request ceiling enforced");
            check(count(array_unique($calls))===17,"$kind: no repeated row after refresh");
        } elseif ($kind==='batch') {
            check($calls===['qa-8@example.invalid','qa-7@example.invalid']&&$m['records_processed']===2&&$m['stop_reason']==='batch_limit',"$kind: cumulative record batch enforced");
            check(($s['cursor']['id']??null)===7&&!isset($s['pending']['2:6']),"$kind: untouched record not journaled");
        } elseif ($kind==='second-yield') {
            check(count($calls)===2&&$out['stop_reason']==='snapshot_yield'&&!isset($out['lanes']['terminal_historical']),"$kind: no second renewal or stale P4");
            check($fetches===2&&($s['cursor']['id']??null)===7,"$kind: one refresh maximum per group");
        } elseif ($kind==='idle') {
            check($calls===['qa-8@example.invalid']&&$m['snapshot_refresh_readmitted']===0,"$kind: no unnecessary readmission for empty fresh queue");
            check($out['stop_reason']==='completed'&&$s['cycle']===1,"$kind: scan completes only once");
        } elseif ($kind==='migration') {
            $t=checkpoint($dir,'terminal_historical');
            check($calls===['qa-8@example.invalid','qa-6@example.invalid','qa-8@example.invalid'],"$kind: refreshed partition routes changed stage to P4");
            check(!isset($s['pending']['2:8'])&&isset($t['pending']['2:8']),"$kind: pending identity transferred without loss");
            check($out['lanes']['terminal_historical']['capisoft_fetch_id']===$m['snapshot_refresh_fetch_id'],"$kind: P4 uses refreshed fetch identity");
        } else {
            check($calls===['qa-8@example.invalid','qa-6@example.invalid'],"$kind: old row discarded, fresh row processed, no repeated retry");
            check($m['snapshot_refresh_readmitted']===1&&$m['ghl_requests']===2&&$m['records_processed']===2,"$kind: one logical lane retains cumulative metrics");
            check($s['cycle']===1&&isset($s['pending']['2:8'],$s['pending']['2:6'])&&!isset($s['pending']['2:7']),"$kind: cursor and pending preserved, no phantom row");
            check(($kind==='p4'?$out['fetch_id']:$out['lanes']['terminal_historical']['capisoft_fetch_id'])===$m['snapshot_refresh_fetch_id'],"$kind: fresh snapshot identity preserved");
        }
        check(quotaCount($dir.'/coordination')===count($calls)+$dailyCalls,"$kind: reservations retained across Daily service");
    }
    if ($waiter!==null) $waiter->close();
    $probe=$live[]=new SnapshotHandoff($dir,2,'historical');check($probe->tryAcquire(),"$kind: snapshot released after group termination");$probe->close();
}
try {
    umask(0077);$root=sys_get_temp_dir().'/sync-v3-b2b3-qa-'.bin2hex(random_bytes(12));if (!mkdir($root,0700)) throw new RuntimeException('qa_root_failed');
    $cfg=require $repo.'/new/lib/sync_v3/defaults.php';
    check(($cfg['coordination']['snapshot_refresh_wait_ms']??null)===0,'refresh disabled by default');
    $cfg['coordination']['demand_aware_admission']=true;$cfg['coordination']['snapshot_handoff_enabled']=true;$cfg['coordination']['snapshot_refresh_wait_ms']=3000;
    $cfg['coordination']['priority_admission_wait_ms']=250;$cfg['coordination']['boundary_priority_wait_ms']=250;$cfg['coordination']['min_request_interval_ms']=0;
    $cfg['runner']['admission_wait_ms']=500;$cfg['runner']['review_retry_seconds']=1;$cfg['runner']['retry_seconds']=1;
    $cfg['project_id']=2;$cfg['ghl_location_id']='qa-location';$cfg['ghl_pipeline_id']='qa-pipeline';$cfg['ghl_stage_field_id']='qa-stage-field';
    $cfg['stage_map']=[16=>'qa-stage'];$cfg['owner_map']=[7=>'qa-owner'];$cfg['terminal_map']=[19=>'won'];
    foreach ([['snapshot_refresh_wait_ms',-1],['snapshot_refresh_wait_ms',30001],['snapshot_refresh_wait_ms',true],['snapshot_handoff_enabled',false]] as [$key,$value]) {
        $bad=$cfg;$bad['coordination'][$key]=$value;
        try {new SyncRunner($bad,$root,capi(static fn()=>envelope([])),mockSearch(static function(){throw new RuntimeException('unexpected HTTP');}),'mock');throw new RuntimeException('invalid policy accepted');}
        catch(InvalidArgumentException $e) {check($e->getMessage()==='invalid_snapshot_refresh_policy','invalid refresh policy rejected: '.$key.'='.json_encode($value));}
    }
    foreach (['pre-admission','recover','cooldown','deadline'] as $kind) direct('coord-'.$kind,$cfg['coordination'],$kind);
    foreach (['recover','p4','pre-admission','idle','migration','batch','budget','second-yield','timeout','day-change','fetch-failure'] as $kind) scenario($kind,$cfg);
    echo "\n========== B2B3 SNAPSHOT REFRESH QA SUMMARY ==========\nAssertions passed: $n\nRESULT: PASS\n";
} catch(Throwable $e) {fwrite(STDERR,"FAIL | ".$e->getMessage()."\nAssertions passed: $n\nRESULT: FAIL\n");$rc=1;}
finally {foreach(array_reverse($live) as $o) $o->close();if ($root!==null&&is_dir($root)) rmTree($root);}
exit($rc);
