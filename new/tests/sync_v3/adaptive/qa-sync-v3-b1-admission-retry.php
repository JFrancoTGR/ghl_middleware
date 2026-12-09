<?php
declare(strict_types=1);
// Local-only QA. The helper tests use a virtual monotonic clock. Integration
// uses real local flock and synthetic HTTP transports, no external API.
if (PHP_SAPI!=='cli'||$argc<2||$argc>3||($argc===3&&$argv[2]!=='--helper-only')) exit(2);
$repo=realpath($argv[1]);
if ($repo===false) exit(2);
require_once $repo.'/new/lib/sync_v3/admission_retry.php';
use SyncV3\AdmissionRetry;
use SyncV3\PriorityCoordinator;
use SyncV3\SyncRunner;
use SyncV3\CapisoftClient;
use SyncV3\HttpClient;
use SyncV3\CheckpointStore;
use SyncV3\RunMetrics;

$n=0;
function check(bool $ok,string $label):void {
    global $n;
    if (!$ok) throw new RuntimeException($label);
    ++$n; echo "PASS | $label\n";
}
function simulate(array $decisions,int $lock=500,int $priority=150,?int $dayAt=null):array {
    $ns=0;$calls=0;$sleeps=[];
    $result=AdmissionRetry::wait(
        static function()use($decisions,&$calls):array {
            $d=$decisions[min($calls++,count($decisions)-1)];
            return ['decision'=>$d,'yield_to'=>$d==='priority_yield'?1:null,'retry_after'=>$d==='cooldown_required'?'60':null];
        },
        static function()use(&$ns,$dayAt):bool{return $dayAt===null||$ns<$dayAt*1000000;},
        $lock,$priority,
        static function()use(&$ns):int{return $ns;},
        static function(int $us)use(&$ns,&$sleeps):void{$sleeps[]=$us;$ns+=$us*1000;});
    return [$result,$calls,$ns/1000000,$sleeps];
}
function removeTree(string $path):void {
    if (is_link($path)||!is_dir($path)) { if (file_exists($path)||is_link($path)) unlink($path);return; }
    foreach (new FilesystemIterator($path,FilesystemIterator::SKIP_DOTS) as $f) removeTree($f->getPathname());
    rmdir($path);
}
function mockCapi(array $rows):CapisoftClient {
    return new CapisoftClient(new HttpClient(static function(string $method,string $url)use($rows):array{
        if ($method!=='GET'||strpos($url,'proyecto_id=2&pagina=1&por_pagina=400')===false) throw new RuntimeException('unexpected mock CAPISoft request');
        return ['status'=>200,'body'=>json_encode(['error'=>false,'data'=>$rows,'paginacion'=>['pagina'=>1,'por_pagina'=>400,'total'=>count($rows),'total_paginas'=>1]],JSON_THROW_ON_ERROR)];
    }),'mock-token');
}
$root=null;$live=[];$rc=0;
try {
    echo "========== B1 | DETERMINISTIC ADMISSION ==========".PHP_EOL;
    [$r,$calls,$ms]=simulate(['admitted']);
    check($r['decision']==='admitted'&&$calls===1&&$ms===0,'uncontended admission has no wait');
    check($r['admission']['admission_retries']===0,'uncontended telemetry');
    [$r,$calls,$ms,$sleeps]=simulate(['priority_yield','priority_yield','admitted']);
    check($r['decision']==='admitted'&&$calls===3&&$ms===100,'transient priority recovers in same admission');
    check($r['admission']['admission_priority_retries']===2&&$r['admission']['admission_priority_recovered']===1,'recovery telemetry');
    check(max($sleeps)<=50000,'poll interval bounded at 50ms');
    [$r,$calls,$ms]=simulate(['priority_yield']);
    check($r['decision']==='priority_yield'&&$calls===3&&$ms===150,'persistent priority stops at cap');
    check($r['yield_to']===1&&$r['admission']['admission_priority_recovered']===0,'final yield preserves target');
    [$r,$calls,$ms]=simulate(['priority_yield','lock_busy']);
    check($r['decision']==='lock_busy'&&$ms===150,'lock contention cannot extend priority cap');
    [$r,$calls,$ms]=simulate(['priority_yield'],80,150);
    check($ms===80&&$r['decision']==='priority_yield','overall admission cap takes precedence');
    [$r,$calls,$ms]=simulate(['lock_busy','lock_busy','priority_yield','admitted']);
    check($r['decision']==='admitted'&&$ms===150&&$r['admission']['admission_priority_recovered']===1,'priority cap starts on first observed yield');
    [$r,$calls,$ms]=simulate(['lock_busy','admitted']);
    check($r['decision']==='admitted'&&$ms===50&&$r['admission']['admission_priority_recovered']===0,'ordinary lock retry is not a priority recovery');
    foreach (['cooldown_required','shared_budget_exhausted','deadline','coordination_error','day_changed'] as $stop) {
        [$r,$calls,$ms]=simulate(['priority_yield',$stop,'admitted']);
        check($r['decision']===$stop&&$calls===2&&$ms===50,"$stop never retried");
    }
    [$r,$calls,$ms]=simulate(['cooldown_required']);
    check($calls===1&&$ms===0&&$r['retry_after']==='60','cooldown preserves retry_after');
    [$r,$calls,$ms]=simulate(['priority_yield','admitted'],500,150,50);
    check($r['decision']==='day_changed'&&$calls===1,'midnight prevents new admission probe');
    [$r,$calls,$ms]=simulate(['admitted'],500,150,0);
    check($r['decision']==='day_changed'&&$calls===0,'day changed before first probe');
    try { simulate(['admitted'],500,5001);throw new RuntimeException('accepted unsafe wait'); }
    catch (InvalidArgumentException $e) {check(true,'priority cap validation');}
    try { AdmissionRetry::wait(static function(){return ['decision'=>'lock_busy'];},static function(){return true;},500,150,static function(){return 0;},static function($us){});throw new RuntimeException('accepted stalled clock'); }
    catch (RuntimeException $e) {check($e->getMessage()==='admission_clock_not_advancing','stalled monotonic clock fails closed');}
    if ($argc===2) {
        require_once $repo.'/new/lib/sync_v3/sync_runner.php';
        echo "\n========== B1 | RUNNER INTEGRATION ==========\n";
        umask(0077);$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sync-v3-b1-qa-'.bin2hex(random_bytes(12));
        if (!mkdir($root,0700)) throw new RuntimeException('private QA root unavailable');
        $coordDir=$root.'/coordination';if (!mkdir($coordDir,0700)) throw new RuntimeException('coord root unavailable');
        $now=new DateTimeImmutable('2026-12-09T12:00:00-06:00');
        $wall=static function()use($now):int{return $now->getTimestamp();};
        $clock=static function()use($now):DateTimeImmutable{return $now;};
        $cfg=require $repo.'/new/lib/sync_v3/defaults.php';
        $cfg['coordination']['demand_aware_admission']=true;
        $cfg['coordination']['priority_admission_wait_ms']=250;
        $cfg['coordination']['min_request_interval_ms']=0;
        $cfg['runner']['admission_wait_ms']=500;
        $cfg['project_id']=2;$cfg['ghl_location_id']='qa-location';$cfg['ghl_pipeline_id']='qa-pipeline';
        $cfg['ghl_stage_field_id']='qa-stage-field';$cfg['stage_map']=[16=>'qa-stage'];$cfg['owner_map']=[7=>'qa-owner'];$cfg['terminal_map']=[19=>'won'];
        $policy=$cfg['coordination'];$row=['id'=>7,'proyecto_id'=>2,'created_at'=>'2026-12-08 11:00:00','etapa_id'=>16,'etapa'=>'Asignado','emails'=>'mock@example.invalid','responsable_id'=>7];
        $calls=0;
        $ghl=new HttpClient(static function(string $method,string $url)use(&$calls):array{
            ++$calls;
            if ($method!=='POST'||strpos($url,'/contacts/search')===false) throw new RuntimeException('unexpected mock GHL request');
            return ['status'=>200,'body'=>'{"contacts":[],"total":0}'];
        });
        $bad=$cfg;$bad['coordination']['demand_aware_admission']=false;
        try {new SyncRunner($bad,$root,mockCapi([]),$ghl,'mock',$clock);throw new RuntimeException('B1 accepted without A');}
        catch (InvalidArgumentException $e) {check($e->getMessage()==='invalid_admission_retry_policy','B1 requires A');}
        $block=$live[]=new PriorityCoordinator($coordDir,'qa-location',1,'daily',$policy,$wall);
        check($block->start()&&$block->enterLane('stage_daily')['decision']==='admitted','P1 holds real API lock');
        $runner=new SyncRunner($cfg,$root,mockCapi([$row]),$ghl,'mock',$clock);
        $out=$runner->run('historical','dry_run');$m=$out['lanes']['stage_historical']??[];
        check($out['stop_reason']==='priority_yield'&&($m['priority_yields']??0)===1,'persistent P1 remains higher priority');
        check(($m['admission_priority_retries']??0)>0&&($m['admission_priority_recovered']??-1)===0,'retry telemetry in runner');
        check($out['ghl_requests']===0&&$calls===0,'waiting does not consume API');
        check(!isset($out['lanes']['terminal_historical']),'B1 preserves B3 scope: abort group on final yield');
        $store=new CheckpointStore($root.'/state',2,'stage_historical','dry_run');
        check($store->load()['revision']===0,'failed admission does not advance lane checkpoint');
        // The next invocation is isolated from the first, including intent filenames.
        $block->close();
        $next=$root.'/recovery';if (!mkdir($next,0700)||!mkdir($next.'/coordination',0700)) throw new RuntimeException('recovery root unavailable');
        $block=$live[]=new PriorityCoordinator($next.'/coordination','qa-location',1,'daily',$policy,$wall);
        check($block->start()&&$block->enterLane('stage_daily')['decision']==='admitted','transient P1 holds API lock');
        $intent=$next.'/coordination/location-'.hash('sha256','qa-location').'/intent-p3-project-2-lane.lock';
        $released=false;
        // Release the competing process only after P3 published its real intent.
        // In this isolated test the injected clock drives the deterministic event.
        $releaseClock=static function()use($now,$block,$intent,&$released):DateTimeImmutable{
            clearstatcache(true,$intent);
            if (!$released&&is_file($intent)) {$block->close();$released=true;}
            return $now;
        };
        $runner=new SyncRunner($cfg,$next,mockCapi([$row]),$ghl,'mock',$releaseClock);
        $out=$runner->run('historical','dry_run');$m=$out['lanes']['stage_historical']??[];
        check($released,'competitor released after ready intent');
        check($out['ok']===true&&$out['capisoft_fetches']===1,'recovers within original snapshot');
        check(($m['admission_priority_recovered']??0)===1&&($m['admission_priority_retries']??0)>0,'real coordinator recovery recorded');
        check($calls===1&&$out['ghl_requests']===1&&($m['records_processed']??0)===1,'exactly one simulated API call and record processed');
        check(($m['priority_yields']??-1)===0&&($m['writes_succeeded']??-1)===0,'recovered wait not counted as final yield or write');
        check(isset($out['lanes']['terminal_historical'])&&$out['lanes']['terminal_historical']['ghl_requests']===0,'second empty lane completes without API');
        $logs=glob($next.'/logs/dry_run/project-2/stage_historical-*.jsonl');$found=false;
        foreach ($logs?:[] as $file) foreach (file($file,FILE_IGNORE_NEW_LINES) as $line) {
            $j=json_decode($line,true,512,JSON_THROW_ON_ERROR);
            if ($j['event']==='RUN_END'&&($j['admission_priority_recovered']??0)===1) $found=true;
        }
        check($found,'recovery metrics persisted in RUN_END');
        $m0=new RunMetrics('dry_run',17);
        check(!array_key_exists('admission_elapsed_ms',$m0->summary()),'legacy and idle summary unchanged');
    }
    echo "\n========== B1 ADMISSION RETRY QA SUMMARY ==========\nAssertions passed: $n\nRESULT: PASS\n";
} catch (Throwable $e) {fwrite(STDERR,"FAIL | ".$e->getMessage()."\nAssertions passed: $n\nRESULT: FAIL\n");$rc=1;}
finally {foreach (array_reverse($live) as $c) $c->close();if ($root!==null&&is_dir($root)) removeTree($root);}
exit($rc);
