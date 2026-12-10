<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit(2);}
$repo=realpath($argv[1]??dirname(__DIR__,4));if($repo===false||$argc>3||($argc===3&&$argv[2]!=='--session-only'))exit(2);
$sessionOnly=$argc===3;
require_once $repo.'/new/lib/sync_v3/adaptive_runtime_session.php';
use SyncV3\{AdaptiveRuntimeSession as Session,ServiceObserver,ServiceMemoryStore,DynamicIntent,SharedServiceLedger,AdaptiveRuntimeConfig};
const LOC='qa-d5-runtime';const NOW=2000000000;
$n=0;$rc=0;$roots=[];$sessions=[];
function check(bool $ok,string $label):void{global $n;if(!$ok)throw new RuntimeException('FAIL: '.$label);++$n;echo "PASS | $label\n";}
function root():string{global $roots;$r=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sync-v3-d5-integrated-'.bin2hex(random_bytes(8));if(!mkdir($r,0700)||!mkdir($r.'/coordination',0700))throw new RuntimeException('fixture_root');$roots[]=$r;return $r;}
function clean(string $p):void{foreach(new FilesystemIterator($p,FilesystemIterator::SKIP_DOTS) as $f){if($f->isDir()&&!$f->isLink())clean($f->getPathname());else unlink($f->getPathname());}rmdir($p);}
function cfg():array{return array_replace((require $GLOBALS['repo'].'/new/lib/sync_v3/defaults.php')['coordination'],['adaptive_priority_enabled'=>true,'demand_aware_admission'=>true,'service_memory_enabled'=>true,'min_request_interval_ms'=>0]);}
function session(string $r,int $id=1,string $mode='productive',?array $cfg=null):Session{global $sessions;$s=new Session($r.'/coordination',LOC,$id,$mode,$cfg??cfg(),[1,2,5,12,13,19]);$sessions[]=$s;return $s;}
function obs(string $r,int $id,string $lane,string $mode='productive'):ServiceObserver{return new ServiceObserver($r,LOC,$id,$lane,$mode);}
function bind(Session $s,ServiceObserver $o,string $lane):void{$s->bind($lane,$o,static function(int $now)use($o):bool{$o->probe(true,$now);return true;});}
function seed(string $r,int $id,string $lane):void{$s=new ServiceMemoryStore($r,LOC,$id,$lane,'productive');for($t=NOW-3600;$t<=NOW-300;$t+=300)$s->observe($t,true);}
function align():array{return ['decision'=>'already_aligned','fully_synced'=>true,'operations_planned'=>0,'operations_not_attempted'=>0,'writes_succeeded'=>0,'writes_failed'=>0,'operations_simulated'=>0,'results'=>[],'stop_reason'=>null,'http'=>null];}
function raises(callable $fn,string $msg):bool{try{$fn();return false;}catch(Throwable $e){return $e->getMessage()===$msg;}}
function lockApi(string $r){$f=fopen($r.'/coordination/location-'.hash('sha256',LOC).'/api.lock','c+b');if(!$f||!flock($f,LOCK_EX|LOCK_NB))throw new RuntimeException('api_fixture');return $f;}
function state(string $r):array{return json_decode(file_get_contents($r.'/coordination/location-'.hash('sha256',LOC).'/adaptive-service-ledger.json'),true,32,JSON_THROW_ON_ERROR);}
function closeLane(Session $s):void{$s->releaseGrant();$s->releaseIntent();}
try{
    $r=root();$a=session($r);check(raises(fn()=>$a->assertScope($r.'/coordination',LOC,1,cfg()),'adaptive_contract_missing'),'no implicit provision');
    $a->provision();check(raises(fn()=>Session::assertNominalAllowed($r.'/coordination',LOC),'adaptive_location_requires_runtime'),'provisioned root rejects nominal runtime');$a->assertScope($r.'/coordination',LOC,1,cfg());check(true,'explicit provisioning and scope check');
    check(raises(fn()=>$a->provision(),'adaptive_contract_exists'),'no reprovision');
    $b=session($r,2);$b->assertScope($r.'/coordination',LOC,2,cfg());check(true,'peer agrees with contract');
    $dry=session($r,2,'dry_run');check(raises(fn()=>$dry->assertScope($r.'/coordination',LOC,2,cfg()),'adaptive_contract_mismatch'),'mixed mode rejected');
    $bad=array_replace(cfg(),['adaptive_max_promoted_grants'=>3]);$m=session($r,2,'productive',$bad);check(raises(fn()=>$m->assertScope($r.'/coordination',LOC,2,$bad),'adaptive_contract_mismatch'),'different limits rejected');
    $bad=array_replace(cfg(),['adaptive_priority_thresholds'=>['stage_daily'=>300,'terminal_daily'=>300,'stage_historical'=>600,'terminal_historical'=>1200]]);$m=session($r,2,'productive',$bad);check(raises(fn()=>$m->assertScope($r.'/coordination',LOC,2,$bad),'adaptive_contract_mismatch'),'different thresholds rejected');
    check(raises(fn()=>$a->assertScope($r.'/coordination',LOC,2,cfg()),'adaptive_session_scope'),'wrong project rejected');
    check(raises(fn()=>AdaptiveRuntimeConfig::assertRuntimeDisabled(cfg()),'adaptive_priority_runtime_not_integrated'),'ordinary CLI guard retained');
    seed($r,1,'terminal_historical');$o=obs($r,1,'terminal_historical');bind($a,$o,'terminal_historical');
    check($a->acquireIntent('terminal_historical',NOW)==='active','fresh P4 publication');
    $x=new DynamicIntent($r.'/coordination',LOC,1,'terminal_historical');$id=$x->inspect('productive',NOW)['metadata']['intent_id'];
    check($a->acquireIntent('terminal_historical',NOW+1)==='active'&&$x->inspect('productive',NOW+1)['metadata']['intent_id']===$id,'retry retains publication');
    $p1=obs($r,2,'stage_daily');bind($b,$p1,'stage_daily');check($b->acquireIntent('stage_daily',NOW+1)==='active','P1 contender');
    $api=lockApi($r);check($a->openGrant(NOW+1)['decision']==='priority_yield','P1 outranks aged P4');
    check(state($r)['grant']===null,'denied admission no grant');
    check($b->openGrant(NOW+1)['decision']==='ready','P1 admitted');
    check($b->gate(NOW+1,true)['decision']==='ready'&&state($r)['grant']['requests_reserved']===1,'P1 durable reservation');
    $b->releaseGrant();fclose($api);$b->releaseIntent();
    $p2=obs($r,2,'terminal_daily');bind($b,$p2,'terminal_daily');check($b->acquireIntent('terminal_daily',NOW+2)==='active','P2 contender');
    $api=lockApi($r);check($a->openGrant(NOW+2)['decision']==='ready','aged P4 selected ahead of native P2');
    $s=state($r);check($s['grant']['nominal_priority']===4&&$s['grant']['effective_priority']===2,'nominal preserved');
    check($a->gate(NOW+2)['decision']==='ready'&&state($r)===$s,'preview does not consume reservation');
    for($i=1;$i<=5;$i++)check($a->gate(NOW+2,true)['decision']==='ready'&&state($r)['grant']['requests_reserved']===$i,'promoted reservation '.$i);
    check($a->gate(NOW+2,true)['adaptive_reason']==='promotion_grant_exhausted','promotion capped');
    check(raises(fn()=>$a->releaseIntent(),'adaptive_release_grant_first'),'cannot release intent before ledger');
    $a->releaseGrant();fclose($api);check(state($r)['promoted_requests']===5,'no refund on boundary release');
    $api=lockApi($r);check($a->openGrant(NOW+3)['decision']==='ready','second bounded grant');
    check($a->gate(NOW+3,true)['decision']==='ready','second grant reservation');
    $o->recordCommitted(align(),NOW+3);check($a->gate(NOW+3)['adaptive_reason']==='effective_service_revokes_promotion','committed service revokes promotion before further request');
    $a->releaseGrant();check($a->openGrant(NOW+3)['adaptive_reason']==='effective_service_revokes_promotion','no reopening stale promoted generation');
    fclose($api);$a->releaseIntent();check($x->inspect('productive',NOW+3)['status']==='inactive','release publication after ledger/API');
    bind($a,$o,'terminal_historical');check($a->acquireIntent('terminal_historical',NOW+3)==='active','snapshot requires new certification');
    $m=$x->inspect('productive',NOW+3)['metadata'];check($m['intent_id']!==$id&&$m['decision']['effective_priority']===4,'snapshot new generation, buffered reset');
    $api=lockApi($r);check($a->openGrant(NOW+3)['decision']==='priority_yield','native P2 protected');
    check($b->openGrant(NOW+3)['decision']==='ready'&&$b->gate(NOW+3,true)['decision']==='ready','native P2 served');
    check(state($r)['promoted_grants']===0&&state($r)['promoted_requests']===0,'native P2 reservation resets allowance');
    $b->releaseGrant();fclose($api);$b->releaseIntent();
    $api=lockApi($r);check($a->openGrant(NOW+4)['decision']==='ready','nominal P4 grant');
    check($a->gate(NOW+183)['adaptive_reason']==='intent_invalidated','expired generation denies reserve');
    check($a->gate(NOW+4)['adaptive_reason']==='intent_invalidated','clock rollback does not restore generation');
    $a->releaseGrant();fclose($api);$a->releaseIntent();
    $o=obs($r,1,'stage_historical');$a->bind('stage_historical',$o,static fn(int $now):bool=>false);
    check($a->acquireIntent('stage_historical',NOW+4)==='probe_unconfirmed'&&!$a->hasIntent(),'no publication without current probe');$a->releaseIntent();
    $o=obs($r,1,'stage_historical');bind($a,$o,'stage_historical');check($a->acquireIntent('stage_historical',NOW+4)==='active','new lane independent');
    $api=lockApi($r);$other=new SharedServiceLedger($r.'/coordination',LOC,[1,2,5,12,13,19]);$other->acquire();
    check($a->openGrant(NOW+4)['decision']==='lock_busy','ledger contention nonblocking');$other->release();
    check($a->openGrant(NOW+4)['decision']==='ready','retry after ledger contention');$a->releaseGrant();fclose($api);$a->releaseIntent();
    check(state($r)['grant']===null,'all grants closed');
    $r2=root();$z=session($r2);$z->provision();seed($r2,1,'stage_historical');$zo=obs($r2,1,'stage_historical');
    $z->bind('stage_historical',$zo,static function(int $t)use($zo):bool{$zo->probe(true,$t);return true;},static fn(int $t):bool=>true);
    check($z->acquireIntent('stage_historical',NOW)==='active','due recovery intent');
    $zi=new DynamicIntent($r2.'/coordination',LOC,1,'stage_historical');check($zi->inspect('productive',NOW)['metadata']['decision']['effective_priority']===3,'due partial recovery deliberately nominal');$z->releaseIntent();
    check($a->summary()['promoted_reservations']===6&&$a->summary()['effective_grants']===1,'durable grant telemetry');
    if (!$sessionOnly) {
        require_once $repo.'/new/lib/sync_v3/priority_coordinator.php';
        $r=root();$a=session($r);$a->provision();$now=NOW;$mono=1000000000;
        $wall=static function()use(&$now):int{return $now;};$tick=static function()use(&$mono):int{return $mono;};
        $o=obs($r,1,'stage_historical');seed($r,1,'stage_historical');
        $c=new \SyncV3\PriorityCoordinator($r.'/coordination',LOC,1,'historical',cfg(),$wall,$tick,adaptive:$a);
        try {
            check($c->start(),'real coordinator start');
            $c->bindAdaptiveLane('stage_historical',$o,static function(int $t)use($o):bool{$o->probe(true,$t);return true;});
            check($c->enterLane('stage_historical')['decision']==='admitted','real coordinator adaptive admission');
            $x=new DynamicIntent($r.'/coordination',LOC,1,'stage_historical');$gen=$x->inspect('productive',$now)['metadata']['intent_id'];
            check(state($r)['grant']['effective_priority']===2,'real grant promotion');
            $budget=$c->budget(17);$budget->reserve();check($budget->used()===1&&state($r)['grant']['requests_reserved']===1,'real budget and ledger reserve together');
            $quota=$r.'/coordination/location-'.hash('sha256',LOC).'/quota.json';$qs=json_decode(file_get_contents($quota),true);check(count($qs['requests'])===1,'shared quota preserved');
            $c->suspendForSnapshot();check(state($r)['grant']===null&&$x->inspect('productive',$now)['status']==='inactive','snapshot releases grant and publication');
            $c->bindAdaptiveLane('stage_historical',$o,static function(int $t)use($o):bool{$o->probe(true,$t);return true;});
            check($c->resumeSnapshot('stage_historical',static fn()=>true)['decision']==='admitted','real snapshot resume');
            check($x->inspect('productive',$now)['metadata']['intent_id']!==$gen,'real resume has new generation');
            check($budget->used()===1,'real resume preserves budget');$budget->reserve();check($budget->used()===2&&count(json_decode(file_get_contents($quota),true)['requests'])===2,'real resume preserves quota');
            $now=NOW+180;check($c->gate()['adaptive_reason']==='intent_invalidated'&&!$c->mayContinue(),'real gates deny expired generation');
            try{$budget->reserve();throw new RuntimeException('expired reserve accepted');}catch(\SyncV3\ApiFailure $e){check($e->reason==='priority_yield','real reserve refuses expired generation');}
            check($budget->used()===2&&count(json_decode(file_get_contents($quota),true)['requests'])===2,'expired reserve charges neither budget nor quota');
            $c->leaveLane();check(state($r)['grant']===null&&$x->inspect('productive',$now)['status']==='inactive','real leave closes grant and intent');
        }finally{$c->close();}
        check(raises(fn()=>new \SyncV3\PriorityCoordinator($r.'/coordination',LOC,2,'daily',array_replace(cfg(),['adaptive_priority_enabled'=>false])),'adaptive_location_requires_runtime'),'real nominal entry rejects adaptive location');
    }
    echo "\n========== D5 INTEGRATED RUNTIME QA SUMMARY ==========\nAssertions passed: $n\nRESULT: PASS\n";
}catch(Throwable $e){fwrite(STDERR,$e->getMessage()."\n");$rc=1;}finally{foreach($sessions as $s){try{closeLane($s);}catch(Throwable $ignored){}}foreach($roots as $r)clean($r);}exit($rc);
