<?php
declare(strict_types=1);
// Local integration QA: actual SyncRunner/locks/checkpoints, mock HTTP only.
// Usage: php qa-sync-v3-b2b2-snapshot-yield.php <absolute repo root>
if (PHP_SAPI!=='cli'||$argc!==2) exit(2);
$repo=realpath($argv[1]);if ($repo===false) exit(2);
require_once $repo.'/new/lib/sync_v3/sync_runner.php';
use SyncV3\SnapshotHandoff;
use SyncV3\SyncRunner;
use SyncV3\PriorityCoordinator;
use SyncV3\CheckpointStore;
use SyncV3\CapisoftClient;
use SyncV3\HttpClient;

$n=0;$root=null;$objects=[];$rc=0;
function check(bool $ok,string $label):void {global $n;if (!$ok) throw new RuntimeException($label);++$n;echo "PASS | $label\n";}
function removeTree(string $path):void {
    if (is_link($path)||!is_dir($path)) {if (file_exists($path)||is_link($path)) unlink($path);return;}
    foreach (new FilesystemIterator($path,FilesystemIterator::SKIP_DOTS) as $f) removeTree($f->getPathname());rmdir($path);
}
function directory(string $name):string {global $root;$p=$root.'/'.$name;if (!mkdir($p,0700,true)) throw new RuntimeException('qa_mkdir_failed');return $p;}
function handoff(string $dir,int $project,string $group):SnapshotHandoff {global $objects;return $objects[]=new SnapshotHandoff($dir,$project,$group);}
function capi(array $rows,?callable $onFetch=null):CapisoftClient {
    return new CapisoftClient(new HttpClient(static function(string $method,string $url)use($rows,$onFetch):array {
        if ($method!=='GET'||strpos($url,'proyecto_id=2&pagina=1&por_pagina=400')===false) throw new RuntimeException('unexpected mock CAPISoft call');
        if ($onFetch!==null) $onFetch();
        return ['status'=>200,'body'=>json_encode(['error'=>false,'data'=>$rows,'paginacion'=>['pagina'=>1,'por_pagina'=>400,'total'=>count($rows),'total_paginas'=>1]],JSON_THROW_ON_ERROR)];
    }),'mock-token');
}
function noHttp():HttpClient {return new HttpClient(static function(){throw new RuntimeException('unexpected GHL request');});}
function rows(bool $terminal=false):array {
    return [
        ['id'=>7,'proyecto_id'=>2,'created_at'=>'2026-12-08 11:00:00','etapa_id'=>$terminal?19:16,'etapa'=>$terminal?'Vendido':'Asignado','emails'=>'one@example.invalid','responsable_id'=>7],
        ['id'=>8,'proyecto_id'=>2,'created_at'=>'2026-12-08 12:00:00','etapa_id'=>$terminal?19:16,'etapa'=>$terminal?'Vendido':'Asignado','emails'=>'two@example.invalid','responsable_id'=>7],
    ];
}
function checkpoint(string $dir,string $lane):array {return (new CheckpointStore($dir.'/state',2,$lane,'dry_run'))->load();}
function loggedYield(string $dir,string $lane):bool {
    foreach (glob($dir.'/logs/dry_run/project-2/'.$lane.'-*.jsonl')?:[] as $file) foreach (file($file,FILE_IGNORE_NEW_LINES) as $line) {
        $j=json_decode($line,true,512,JSON_THROW_ON_ERROR);
        if ($j['event']==='RUN_END'&&$j['stop_reason']==='snapshot_yield') return true;
    }
    return false;
}
function quotaCount(string $dir):int {
    $q=json_decode(file_get_contents($dir.'/coordination/location-'.hash('sha256','qa-location').'/quota.json'),true,512,JSON_THROW_ON_ERROR);
    return count($q['requests']);
}
function scenario(string $name,array $cfg,callable $clock,string $kind):void {
    $dir=directory($name);$terminal=$kind==='p4';$lane=$terminal?'terminal_historical':'stage_historical';
    $waiter=handoff($dir,$kind==='other-project'?1:2,'daily');$calls=0;$fetches=0;
    $source=rows($terminal);$duringFetch=$kind==='before-admission';
    $ghl=new HttpClient(static function(string $method,string $url)use(&$calls,$waiter,$duringFetch,$kind):array {
        ++$calls;
        if (!$duringFetch&&$calls===1) {
            if (!$waiter->announceDailyWaiter()) throw new RuntimeException('could not announce waiter');
            if ($kind==='in-record') {
                if ($method!=='POST'||strpos($url,'/contacts/search')===false) throw new RuntimeException('unexpected lookup');
                return ['status'=>200,'body'=>'{"contacts":[{"id":"qa-contact","opportunities":[]}],"total":1}'];
            }
        }
        if ($kind==='in-record'&&$calls===2) {
            // Waiter is present, but an in-progress record must finish with its
            // original protected snapshot. Daily cannot acquire yet.
            if ($method!=='GET'||strpos($url,'/contacts/qa-contact')===false||$waiter->tryAcquire()) throw new RuntimeException('record interrupted or snapshot released prematurely');
            return ['status'=>200,'body'=>'{"contact":{"id":"qa-contact","opportunities":[]}}'];
        }
        if ($method!=='POST'||strpos($url,'/contacts/search')===false) throw new RuntimeException('unexpected mock GHL call');
        return ['status'=>200,'body'=>'{"contacts":[],"total":0}'];
    });
    $runner=new SyncRunner($cfg,$dir,capi($source,static function()use(&$fetches,$duringFetch,$waiter){++$fetches;if ($duringFetch&&!$waiter->announceDailyWaiter()) throw new RuntimeException('waiter not published');}),$ghl,'mock',$clock);
    $out=$runner->run('historical','dry_run');$m=$out['lanes'][$lane]??[];$s=checkpoint($dir,$lane);
    if (in_array($kind,['disabled','other-project'],true)) {
        check($out['ok']===true&&$out['stop_reason']==='completed',"$name: no inappropriate snapshot yield");
        check($calls===2&&$out['ghl_requests']===2,"$name: both records processed");
        check(!loggedYield($dir,$lane),"$name: no snapshot_yield telemetry");
        $waiter->close();return;
    }
    $expected=$duringFetch?0:($kind==='in-record'?2:1);
    check($out['ok']===true&&$out['stop_reason']==='snapshot_yield',"$name: safe successful deferral");
    check($fetches===1&&$out['capisoft_fetches']===1,"$name: no implicit refetch or resume");
    check(($m['stop_reason']??null)==='snapshot_yield'&&($m['priority_yields']??-1)===0,"$name: snapshot distinct from API priority");
    check($calls===$expected&&$out['ghl_requests']===$expected,"$name: exact API consumption before yield");
    check(($m['records_processed']??-1)===($duringFetch?0:1),"$name: record boundary respected");
    if ($duringFetch) check($s['revision']===0&&$s['cursor']===null&&count($s['pending'])===0,"$name: no checkpoint progress before admission");
    else {
        check(($s['cursor']['id']??null)===8&&isset($s['pending']['2:8'])&&!isset($s['pending']['2:7']),"$name: completed record journal persists; unstarted row untouched");
        check($s['cycle']===0,"$name: no false completed scan");
        check(quotaCount($dir)===$expected,"$name: shared quota not refunded");
    }
    if (!$terminal) check(!isset($out['lanes']['terminal_historical']),"$name: P4 not run using invalidated snapshot");
    check(loggedYield($dir,$lane),"$name: RUN_END persists snapshot_yield");
    check($waiter->tryAcquire()&&$waiter->ownsSnapshot(),"$name: Daily can acquire after Historical release");
    // Independent coordinator demonstrates API and group locks were released.
    global $objects;
    $coord=$objects[]=new PriorityCoordinator($dir.'/coordination','qa-location',2,'daily',$cfg['coordination'],static function()use($clock){return $clock()->getTimestamp();});
    check($coord->start()&&$coord->enterLane('stage_daily')['decision']==='admitted',"$name: Daily API admission available");
    $coord->close();
    $waiter->close();
    $historical=handoff($dir,2,'historical');
    check(!$historical->dailyWaiting()&&$historical->tryAcquire(),"$name: no stale waiter or snapshot lock");$historical->close();
    if ($kind==='p3') {
        // A subsequent invocation may use a fresh source. B2b.2 never resumes
        // the old invocation; a real Daily runner can execute in between.
        $daily=new SyncRunner($cfg,$dir,capi([]),noHttp(),'mock',$clock);
        $d=$daily->run('daily','dry_run');
        check($d['ok']===true&&$d['stop_reason']==='completed'&&$d['capisoft_fetches']===1&&$d['ghl_requests']===0,'p3: real empty Daily group runs without API demand');
        $nextCalls=0;$nextFetches=0;
        $next=new SyncRunner($cfg,$dir,capi($source,static function()use(&$nextFetches){++$nextFetches;}),new HttpClient(static function(string $method,string $url)use(&$nextCalls):array{
            if ($method!=='POST'||strpos($url,'/contacts/search')===false) throw new RuntimeException('unexpected next-run GHL call');++$nextCalls;return ['status'=>200,'body'=>'{"contacts":[],"total":0}'];
        }),'mock',$clock);
        $nextOut=$next->run('historical','dry_run');$nextState=checkpoint($dir,$lane);
        check($nextOut['ok']===true&&$nextFetches===1&&$nextCalls===1,'p3: fresh invocation processes only remaining row');
        check(isset($nextState['pending']['2:8'],$nextState['pending']['2:7'])&&$nextState['cycle']===1,'p3: fresh invocation completes original scan safely');
        check(quotaCount($dir)===2,'p3: both invocations retain shared quota');
    }
}
try {
    umask(0077);$root=sys_get_temp_dir().'/sync-v3-b2b2-qa-'.bin2hex(random_bytes(12));if (!mkdir($root,0700)) throw new RuntimeException('private QA root unavailable');
    $now=new DateTimeImmutable('2026-12-09T12:00:00-06:00');$clock=static function()use($now):DateTimeImmutable{return $now;};
    $cfg=require $repo.'/new/lib/sync_v3/defaults.php';
    check(($cfg['coordination']['snapshot_handoff_enabled']??null)===false,'B2b.2 disabled by default');
    $cfg['coordination']['demand_aware_admission']=true;$cfg['coordination']['priority_admission_wait_ms']=250;$cfg['coordination']['boundary_priority_wait_ms']=250;
    $cfg['coordination']['min_request_interval_ms']=0;$cfg['runner']['admission_wait_ms']=500;
    $cfg['project_id']=2;$cfg['ghl_location_id']='qa-location';$cfg['ghl_pipeline_id']='qa-pipeline';$cfg['ghl_stage_field_id']='qa-stage-field';
    $cfg['stage_map']=[16=>'qa-stage'];$cfg['owner_map']=[7=>'qa-owner'];$cfg['terminal_map']=[19=>'won'];
    $bad=$cfg;$bad['coordination']['snapshot_handoff_enabled']=1;
    try {new SyncRunner($bad,$root,capi([]),noHttp(),'mock',$clock);throw new RuntimeException('invalid flag accepted');}
    catch (InvalidArgumentException $e) {check($e->getMessage()==='invalid_snapshot_handoff_policy','B2b.2 requires boolean flag');}
    $bad=$cfg;$bad['coordination']['snapshot_handoff_enabled']=true;$bad['coordination']['demand_aware_admission']=false;$bad['coordination']['priority_admission_wait_ms']=0;$bad['coordination']['boundary_priority_wait_ms']=0;
    try {new SyncRunner($bad,$root,capi([]),noHttp(),'mock',$clock);throw new RuntimeException('B2b.2 accepted without A');}
    catch (InvalidArgumentException $e) {check($e->getMessage()==='invalid_snapshot_handoff_policy','B2b.2 requires demand-aware admission');}
    scenario('disabled',$cfg,$clock,'disabled');
    $cfg['coordination']['snapshot_handoff_enabled']=true;
    scenario('p3',$cfg,$clock,'p3');
    scenario('p4',$cfg,$clock,'p4');
    scenario('in-record',$cfg,$clock,'in-record');
    scenario('before-admission',$cfg,$clock,'before-admission');
    scenario('other-project',$cfg,$clock,'other-project');
    // Actual Daily runner timeout with a real Historical snapshot lock.
    $dir=directory('daily-timeout');$h=handoff($dir,2,'historical');check($h->tryAcquire(),'daily timeout: Historical holds snapshot');
    $short=$cfg;$short['runner']['admission_wait_ms']=40;$fetched=0;
    $runner=new SyncRunner($short,$dir,capi([],static function()use(&$fetched){++$fetched;}),noHttp(),'mock',$clock);
    $out=$runner->run('daily','dry_run');
    check($out['ok']===true&&$out['stop_reason']==='lock_busy'&&$out['capisoft_fetches']===0&&$fetched===0,'daily timeout: no fetch without snapshot');
    check($h->ownsSnapshot()&&!$h->dailyWaiting(),'daily timeout: waiter cancelled, historical remains protected');
    $h->close();$out=$runner->run('daily','dry_run');
    check($out['ok']===true&&$out['stop_reason']==='completed'&&$fetched===1,'daily timeout: next Daily invocation admitted');
    // While P3 waits on API admission, inject a same-project waiter after its
    // own lane intent is published; the admission retry must stop without API.
    $dir=directory('admission-wait');mkdir($dir.'/coordination',0700);
    $block=$objects[]=new PriorityCoordinator($dir.'/coordination','qa-location',1,'daily',$cfg['coordination'],static function()use($now){return $now->getTimestamp();});
    check($block->start()&&$block->enterLane('stage_daily')['decision']==='admitted','admission wait: P1 holds API');
    $waiter=handoff($dir,2,'daily');$published=false;
    $intent=$dir.'/coordination/location-'.hash('sha256','qa-location').'/intent-p3-project-2-lane.lock';
    $eventClock=static function()use($now,$intent,$waiter,&$published):DateTimeImmutable {
        clearstatcache(true,$intent);if (!$published&&is_file($intent)) {$published=$waiter->announceDailyWaiter();}return $now;
    };
    $runner=new SyncRunner($cfg,$dir,capi(rows()),noHttp(),'mock',$eventClock);
    $out=$runner->run('historical','dry_run');
    check($published&&$out['ok']===true&&$out['stop_reason']==='snapshot_yield','admission wait: snapshot request aborts API admission');
    check($out['ghl_requests']===0&&checkpoint($dir,'stage_historical')['revision']===0,'admission wait: no reservation or cursor advance');
    check($waiter->tryAcquire(),'admission wait: same-project snapshot transferred');
    $waiter->close();$block->close();
    echo "\n========== B2B2 SNAPSHOT YIELD QA SUMMARY ==========\nAssertions passed: $n\nRESULT: PASS\n";
} catch(Throwable $e) {fwrite(STDERR,"FAIL | ".$e->getMessage()."\nAssertions passed: $n\nRESULT: FAIL\n");$rc=1;}
finally {foreach(array_reverse($objects) as $o) $o->close();if ($root!==null&&is_dir($root)) removeTree($root);}
exit($rc);
