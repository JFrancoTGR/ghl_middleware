<?php
declare(strict_types=1);
// Local QA only: temporary private storage, synthetic clocks/transports.
if (PHP_SAPI!=='cli'||$argc!==2) exit(2);
$repo=realpath($argv[1]);
if ($repo===false) exit(2);
require_once $repo.'/new/lib/sync_v3/sync_runner.php';
use SyncV3\PriorityCoordinator;
use SyncV3\SyncRunner;
use SyncV3\CapisoftClient;
use SyncV3\HttpClient;
use SyncV3\CheckpointStore;
use SyncV3\RunMetrics;
use SyncV3\ApiFailure;

$n=0;$root=null;$live=[];$rc=0;
function check(bool $ok,string $label):void {
    global $n;
    if (!$ok) throw new RuntimeException($label);
    ++$n;echo "PASS | $label\n";
}
function rmTree(string $path):void {
    if (is_link($path)||!is_dir($path)) {if (file_exists($path)||is_link($path)) unlink($path);return;}
    foreach (new FilesystemIterator($path,FilesystemIterator::SKIP_DOTS) as $f) rmTree($f->getPathname());
    rmdir($path);
}
function directory(string $name):string {
    global $root;
    $p=$root.'/'.$name;
    if (!mkdir($p,0700,true)) throw new RuntimeException('qa_mkdir_failed');
    return $p;
}
function expectApi(callable $fn,string $reason,string $label):void {
    try {$fn();} catch (ApiFailure $e) {check($e->reason===$reason,$label);return;}
    throw new RuntimeException($label.' (no ApiFailure)');
}
function direct(string $name,array $policy,string $behavior,string $lane='stage_historical',int $waitMs=250):void {
    global $live;
    $dir=directory($name);$ns=0;$wall=1796839200;$sleeps=0;$urgent=null;$urgentCalls=0;$sameDay=true;
    $w=static function()use(&$wall):int{return $wall;};
    $m=static function()use(&$ns):int{return $ns;};
    $day=static function()use(&$sameDay):bool{return $sameDay;};
    $pause=static function(int $us)use(&$ns,&$sleeps,&$urgent,&$urgentCalls,&$sameDay,$behavior):void {
        $ns+=$us*1000;++$sleeps;
        if ($behavior==='day_changed') {$sameDay=false;return;}
        if ($behavior==='persistent'||$behavior==='deadline') return;
        if ($urgent!==null&&$urgentCalls===0) {
            if ($urgent->enterLane('stage_daily')['decision']!=='admitted') throw new RuntimeException('urgent could not acquire released API lock');
            $ub=$urgent->budget(20);
            $ub->reserve();++$urgentCalls;
            if ($behavior==='cooldown') $ub->markRateLimited('60');
            $urgent->close();
        }
    };
    if ($behavior==='quota') {
        $policy['window_limit']=20;
        $seed=$live[]=new PriorityCoordinator($dir,'qa-location',4,'daily',$policy,$w,$m);
        if (!$seed->start()||$seed->enterLane('stage_daily')['decision']!=='admitted') throw new RuntimeException('quota seed admission failed');
        $sb=$seed->budget(18);for ($i=0;$i<18;++$i) $sb->reserve();
        $seed->close();
    }
    if ($behavior==='deadline') $policy['deadline_seconds']=1;
    $h=$live[]=new PriorityCoordinator($dir,'qa-location',2,'historical',$policy,$w,$m,$pause);
    $urgent=$live[]=new PriorityCoordinator($dir,'qa-location',1,'daily',$policy,$w,$m,static function(int $us)use(&$ns):void{$ns+=$us*1000;});
    $limit=$lane==='stage_historical'?17:12;
    check($h->start()&&$h->enterLane($lane)['decision']==='admitted',"$name: Historical admitted");
    $budget=$h->budget($limit);$budget->reserve();$budget->observeResponse(200,[]);
    check($budget->used()===1,"$name: first reservation charged");
    if ($behavior==='deadline') $ns=900000000;
    check($urgent->start()&&$urgent->enterLane('stage_daily')['decision']==='lock_busy',"$name: urgent intent waits for API lock");
    $g=$h->historicalBoundaryGate($day,$waitMs);$r=$g['boundary_recovery']??[];
    if ($behavior==='recover') {
        check($g['decision']==='ready'&&($r['boundary_recovered']??0)===1,"$name: recovery in same lane");
        check($urgentCalls===1&&$sleeps>=1,"$name: urgent request served during pause");
        check($budget->used()===1&&$budget->remaining()===$limit-1,"$name: original budget conserved");
        check($h->resourceMetrics()->summary()['ghl_http_responses']===1,"$name: original API metrics conserved");
        $resumeNs=$ns;
        $budget->reserve();$budget->observeResponse(200,[]);
        if ($policy['min_request_interval_ms']>0) check($ns-$resumeNs >= $policy['min_request_interval_ms']*1000000,"$name: pacing re-anchored after resume");
        check($budget->used()===2&&$h->resourceMetrics()->summary()['ghl_http_responses']===2,"$name: same budget and epoch still usable");
        $quota=json_decode(file_get_contents($dir.'/location-'.hash('sha256','qa-location').'/quota.json'),true,512,JSON_THROW_ON_ERROR);
        check(count($quota['requests'])===3,"$name: all reservations share one quota");
        $second=$live[]=new PriorityCoordinator($dir,'qa-location',3,'daily',$policy,$w,$m);
        check($second->start()&&$second->enterLane('stage_daily')['decision']==='lock_busy',"$name: second urgent intent visible");
        $before=$sleeps;$g2=$h->historicalBoundaryGate($day,250);
        check($g2['decision']==='priority_yield'&&!isset($g2['boundary_recovery'])&&$before===$sleeps,"$name: at most one pause per lane");
        $h->leaveLane();
        expectApi(static function()use($budget){$budget->reserve();},'coordination_error',"$name: old budget invalid after lane release");
        $second->close();
        if ($lane==='stage_historical') {
            check($h->enterLane('terminal_historical')['decision']==='admitted',"$name: next lane admission remains valid");
            $h->budget(12);$h->leaveLane();
        }
    } else {
        $expected=['persistent'=>'priority_yield','day_changed'=>'day_changed','cooldown'=>'cooldown_required','quota'=>'shared_budget_exhausted','deadline'=>'deadline'][$behavior];
        check($g['decision']===$expected&&($r['boundary_recovered']??-1)===0,"$name: $expected stops recovery");
        check(($r['boundary_wait_ms']??999)<=$waitMs,"$name: bounded wait");
        check($budget->used()===1,"$name: failed recovery adds no Historical reservation");
        expectApi(static function()use($budget){$budget->reserve();},'coordination_error',"$name: no use of released budget after failed recovery");
    }
    $h->close();$urgent->close();
}
function capi(array $rows):CapisoftClient {
    return new CapisoftClient(new HttpClient(static function(string $method,string $url)use($rows):array {
        if ($method!=='GET'||strpos($url,'proyecto_id=2&pagina=1&por_pagina=400')===false) throw new RuntimeException('unexpected CAPISoft call');
        return ['status'=>200,'body'=>json_encode(['error'=>false,'data'=>$rows,'paginacion'=>['pagina'=>1,'por_pagina'=>400,'total'=>count($rows),'total_paginas'=>1]],JSON_THROW_ON_ERROR)];
    }),'mock-token');
}
function runnerScenario(string $name,array $cfg,bool $midRecord):void {
    global $live;
    $dir=directory($name);mkdir($dir.'/coordination',0700);
    $now=new DateTimeImmutable('2026-12-09T12:00:00-06:00');
    $wall=static function()use($now):int{return $now->getTimestamp();};
    $competitor=null;$released=false;$calls=0;$urgentCalls=0;
    $rows=[
        ['id'=>7,'proyecto_id'=>2,'created_at'=>'2026-12-08 11:00:00','etapa_id'=>16,'etapa'=>'Asignado','emails'=>'one@example.invalid','responsable_id'=>7],
        ['id'=>8,'proyecto_id'=>2,'created_at'=>'2026-12-08 12:00:00','etapa_id'=>16,'etapa'=>'Asignado','emails'=>'two@example.invalid','responsable_id'=>7],
    ];
    $clock=static function()use($now,&$competitor,&$released,&$urgentCalls,$midRecord):DateTimeImmutable {
        if (!$midRecord&&$competitor!==null&&!$released) {
            $g=$competitor->enterLane('stage_daily');
            if ($g['decision']==='admitted') {
                $b=$competitor->budget(20);$b->reserve();++$urgentCalls;
                $competitor->close();$released=true;
            } elseif ($g['decision']!=='lock_busy') throw new RuntimeException('unexpected urgent admission outcome');
        }
        return $now;
    };
    $ghl=new HttpClient(static function(string $method,string $url)use($dir,$cfg,$wall,&$competitor,&$calls,$midRecord):array {
        global $live;
        if ($method!=='POST'||strpos($url,'/contacts/search')===false) throw new RuntimeException('unexpected GHL transport');
        if (++$calls===1) {
            $competitor=$live[]=new PriorityCoordinator($dir.'/coordination','qa-location',1,'daily',$cfg['coordination'],$wall);
            if (!$competitor->start()||$competitor->enterLane('stage_daily')['decision']!=='lock_busy') throw new RuntimeException('could not publish competing intent');
            if ($midRecord) return ['status'=>200,'body'=>'{"contacts":[{"id":"qa-contact","opportunities":[]}],"total":1}'];
        }
        return ['status'=>200,'body'=>'{"contacts":[],"total":0}'];
    });
    $runner=new SyncRunner($cfg,$dir,capi($rows),$ghl,'mock',$clock);
    $out=$runner->run('historical','dry_run');$m=$out['lanes']['stage_historical']??[];
    $s=(new CheckpointStore($dir.'/state',2,'stage_historical','dry_run'))->load();
    if (!$midRecord) {
        check($out['ok']===true&&$out['capisoft_fetches']===1,"$name: one protected snapshot");
        check($released&&$urgentCalls===1,"$name: urgent served during boundary recovery");
        check($calls===2&&$out['ghl_requests']===2&&($m['records_processed']??0)===2,"$name: two records, no duplicate API calls");
        check(($m['boundary_recovered']??0)===1&&($m['priority_yields']??-1)===0,"$name: recovery telemetry, no final yield");
        check(count($s['pending'])===2&&$s['cycle']===1,"$name: cursor and pending persisted across recovery");
        check(isset($out['lanes']['terminal_historical'])&&$out['lanes']['terminal_historical']['ghl_requests']===0,"$name: following empty lane preserved");
        $found=false;foreach (glob($dir.'/logs/dry_run/project-2/stage_historical-*.jsonl')?:[] as $file) foreach (file($file,FILE_IGNORE_NEW_LINES) as $line) {
            $j=json_decode($line,true,512,JSON_THROW_ON_ERROR);
            if ($j['event']==='RUN_END'&&($j['boundary_recovered']??0)===1) $found=true;
        }
        check($found,"$name: recovery persisted in RUN_END");
    } else {
        check($out['stop_reason']==='priority_yield'&&$calls===1,"$name: in-record yield is not recovered");
        check(!isset($m['boundary_recovered'])&&count($s['pending'])===1,"$name: interrupted record remains pending, no boundary recovery");
        check(!isset($out['lanes']['terminal_historical']),"$name: existing abort-group safety preserved");
    }
    if ($competitor!==null) $competitor->close();
}
try {
    umask(0077);$root=sys_get_temp_dir().'/sync-v3-b2a-qa-'.bin2hex(random_bytes(12));
    if (!mkdir($root,0700)) throw new RuntimeException('private QA root unavailable');
    $cfg=require $repo.'/new/lib/sync_v3/defaults.php';
    check(($cfg['coordination']['boundary_priority_wait_ms']??null)===0,'B2a disabled by default');
    $cfg['coordination']['demand_aware_admission']=true;
    $cfg['coordination']['priority_admission_wait_ms']=250;
    $cfg['coordination']['boundary_priority_wait_ms']=250;
    $cfg['coordination']['min_request_interval_ms']=0;
    $cfg['runner']['admission_wait_ms']=500;
    $cfg['project_id']=2;$cfg['ghl_location_id']='qa-location';$cfg['ghl_pipeline_id']='qa-pipeline';
    $cfg['ghl_stage_field_id']='qa-stage-field';$cfg['stage_map']=[16=>'qa-stage'];$cfg['owner_map']=[7=>'qa-owner'];$cfg['terminal_map']=[19=>'won'];
    $bad=$cfg;$bad['coordination']['boundary_priority_wait_ms']=5001;
    try {new SyncRunner($bad,$root,capi([]),new HttpClient(static function(){throw new RuntimeException('unexpected HTTP');}),'mock');throw new RuntimeException('unsafe bound accepted');}
    catch (InvalidArgumentException $e) {check($e->getMessage()==='invalid_boundary_recovery_policy','B2a wait bound validated');}
    $bad=$cfg;$bad['coordination']['priority_admission_wait_ms']=0;$bad['coordination']['demand_aware_admission']=false;
    try {new SyncRunner($bad,$root,capi([]),new HttpClient(static function(){throw new RuntimeException('unexpected HTTP');}),'mock');throw new RuntimeException('B2a accepted without A');}
    catch (InvalidArgumentException $e) {check($e->getMessage()==='invalid_boundary_recovery_policy','B2a requires A');}
    $policy=$cfg['coordination'];
    direct('recover',$policy,'recover');
    direct('recover-p4',$policy,'recover','terminal_historical');
    $paced=$policy;$paced['min_request_interval_ms']=250;
    direct('recover-paced',$paced,'recover','stage_historical',1000);
    direct('persistent',$policy,'persistent');
    direct('day-change',$policy,'day_changed');
    direct('cooldown',$policy,'cooldown');
    direct('shared-quota',$policy,'quota');
    direct('deadline',$policy,'deadline');
    $legacy=new RunMetrics('dry_run',17);
    check(!isset($legacy->summary()['boundary_recovered']),'legacy metrics shape unchanged');
    runnerScenario('runner-recover',$cfg,false);
    runnerScenario('runner-mid-record',$cfg,true);
    echo "\n========== B2A BOUNDARY RECOVERY QA SUMMARY ==========\nAssertions passed: $n\nRESULT: PASS\n";
} catch (Throwable $e) {fwrite(STDERR,"FAIL | ".$e->getMessage()."\nAssertions passed: $n\nRESULT: FAIL\n");$rc=1;}
finally {foreach (array_reverse($live) as $c) $c->close();if ($root!==null&&is_dir($root)) rmTree($root);}
exit($rc);
