<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(403);exit(2);}
$repo=realpath($argv[1]??dirname(__DIR__,4));if($repo===false||$argc>2)exit(2);
require_once $repo.'/new/lib/sync_v3/dynamic_publication_lifecycle.php';
use SyncV3\{DynamicPublicationLifecycle as Lifecycle,DynamicIntent,ServiceMemory,ServiceMemoryStore,ServiceObserver,LaneIntentLease,AdaptiveRuntimeConfig};
const LOC='qa-d5b3a';const NOW=2000000000;
$n=0;$rc=0;$roots=[];
function check(bool $ok,string $label):void {global $n;if(!$ok)throw new RuntimeException('FAIL: '.$label);++$n;echo "PASS | $label\n";}
function root():string {global $roots;$r=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sync-v3-d5b3a-'.bin2hex(random_bytes(8));if(!mkdir($r,0700))throw new RuntimeException('fixture_root');$roots[]=$r;return $r;}
function clean(string $p):void {foreach(new FilesystemIterator($p,FilesystemIterator::SKIP_DOTS) as $f){if($f->isDir()&&!$f->isLink())clean($f->getPathname());else unlink($f->getPathname());}rmdir($p);}
function cfg():array{return ['adaptive_priority_enabled'=>true,'demand_aware_admission'=>true,'service_memory_enabled'=>true];}
function life(string $r,string $lane='terminal_historical',string $mode='productive',int $p=1,?array $cfg=null):Lifecycle{return new Lifecycle($r.'/coordination',LOC,$p,$lane,$mode,$cfg??cfg());}
function obs(string $r,string $lane='terminal_historical',string $mode='productive',int $p=1):ServiceObserver{return new ServiceObserver($r,LOC,$p,$lane,$mode);}
function intent(string $r,string $lane='terminal_historical',int $p=1):DynamicIntent{return new DynamicIntent($r.'/coordination',LOC,$p,$lane);}
function seed(string $r,int $end=NOW-300):array{$s=new ServiceMemoryStore($r,LOC,1,'terminal_historical','productive');for($t=NOW-3600;$t<=$end;$t+=300)$state=$s->observe($t,true);return $state;}
function take(string $p){$f=fopen($p,'c+b');if(!$f||!flock($f,LOCK_EX|LOCK_NB))throw new RuntimeException('fixture_lock');return $f;}
function freeLock(string $p):bool{$f=fopen($p,'c+b');if(!$f)throw new RuntimeException('fixture_lock');$ok=flock($f,LOCK_EX|LOCK_NB);if($ok)flock($f,LOCK_UN);fclose($f);return $ok;}
function raises(callable $f,string $msg):bool{try{$f();return false;}catch(Throwable $e){return $e->getMessage()===$msg;}}
function aligned():array{return ['decision'=>'already_aligned','fully_synced'=>true,'operations_planned'=>0,'operations_not_attempted'=>0,'writes_succeeded'=>0,'writes_failed'=>0,'operations_simulated'=>0,'results'=>[],'stop_reason'=>null,'http'=>null];}
try {
    $r=root();$o=obs($r);$l=life($r,cfg:[]);$o->probe(true,NOW);
    check($l->status(NOW)==='disabled','missing flag disabled');
    check($l->acquire($o,NOW)==='disabled','disabled acquisition no-op');
    check($l->ownedPublication()===null&&!file_exists($r.'/coordination')&&!file_exists($r.'/service-memory'),'disabled creates no files');
    check($o->prepareAdaptiveDecision(cfg(),NOW)['status']==='prepared','disabled does not consume probe');
    check(raises(fn()=>life($r,cfg:['adaptive_priority_enabled'=>true]),'adaptive_priority_requires_memory_and_demand'),'dependency guard retained');
    check(raises(fn()=>AdaptiveRuntimeConfig::assertRuntimeDisabled(cfg()),'adaptive_priority_runtime_not_integrated'),'runtime activation still blocked');
    mkdir($r.'/coordination',0700);$l=life($r);$o=obs($r);$x=intent($r);
    check($l->status(NOW)==='unowned','initial unowned');
    check($l->acquire($o,NOW)==='probe_unconfirmed','no probe no publication');
    $o->probe(false,NOW);check($l->acquire($o,NOW)==='probe_unconfirmed','idle no publication');
    $o->probe(null,NOW);check($l->acquire($o,NOW)==='probe_unconfirmed','unknown no publication');
    $o->probe(true,NOW);check($l->acquire($o,NOW+1)==='probe_unconfirmed','stale probe denied');
    check($l->acquire($o,NOW)==='probe_unconfirmed','stale attempt cannot revive readiness after rollback');
    check(!file_exists($x->metadataPath()),'no metadata on absent readiness');
    check(raises(fn()=> $l->status(0),'invalid_adaptive_clock'),'invalid clock explicit');
    $o=obs($r);$state=seed($r);$o->probe(true,NOW);
    check($l->acquire($o,NOW)==='active','fresh confirmed probe publishes');
    $m=$l->ownedPublication();$id=$m['intent_id'];$raw=file_get_contents($x->metadataPath());
    check($m===$x->inspect('productive',NOW)['metadata'],'owner envelope equals externally published envelope');
    check($m['decision']['effective_priority']===2&&$m['decision']['memory_revision']===$state['revision'],'uses persisted promoted decision');
    check($m['expires_at']===NOW+180,'D2 TTL authoritative');
    check($o->prepareAdaptiveDecision(cfg(),NOW)['status']==='probe_unconfirmed','probe consumed');
    check($l->ownedPublication()['decision']['review_only']===null,'no fabricated review proof');
    $copy=$l->ownedPublication();$copy['expires_at']=NOW+999;check($l->ownedPublication()===$m,'copy cannot mutate owner envelope');
    check($l->acquire($o,NOW+60)==='active','owned retry needs no new probe');
    check($l->ownedPublication()===$m&&file_get_contents($x->metadataPath())===$raw,'retry never rewrites or extends generation');
    check($l->status(NOW+179)==='active','last valid TTL second');
    check($l->status(NOW+180)==='invalidated','exclusive expiry boundary');
    check($l->acquire($o,NOW+181)==='invalidated','expired owner cannot renew implicitly');
    check($l->status(NOW+179)==='invalidated','rollback cannot resurrect invalidated generation');
    check(!freeLock($x->nominalPath()),'invalidated owner retains lock until safe release');
    check($x->inspect('productive',NOW+180)['status']==='expired','external reader agrees expiry');
    $l->release();check($l->status(NOW+181)==='unowned'&&$l->ownedPublication()===null,'release clears ownership');
    check(freeLock($x->nominalPath())&&$x->inspect('productive',NOW+181)['status']==='inactive','release frees nominal and generation');
    $l->release();check($l->acquire($o,NOW+181)==='probe_unconfirmed','release cannot reuse consumed probe');
    $o->probe(true,NOW+181);check($l->acquire($o,NOW+181)==='active','reprobe permits fresh generation');
    check($l->ownedPublication()['intent_id']!==$id,'new generation distinct');
    check($l->status(NOW+182)==='active'&&$l->status(NOW+181)==='invalidated','rollback within TTL latches');
    $l->release();
    $o->probe(true,NOW+182);check($l->acquire($o,NOW+182)==='active','snapshot fixture');$old=$l->ownedPublication()['intent_id'];$l->release();
    check($l->acquire($o,NOW+182)==='probe_unconfirmed','same-second snapshot requires new probe');
    $o->recordCommitted(aligned(),NOW+182);$o->probe(true,NOW+182);check($l->acquire($o,NOW+182)==='active','new snapshot after committed evidence');
    check($l->ownedPublication()['intent_id']!==$old&&$l->ownedPublication()['decision']['effective_priority']===4,'buffered service veto retained on new generation');$l->release();
    $o=obs($r);$o->probe(true,NOW);$block=take($x->nominalPath());
    check($l->acquire($o,NOW)==='busy'&&$l->ownedPublication()===null,'nominal contention leaves no owner');
    fclose($block);check($l->acquire($o,NOW)==='probe_unconfirmed','busy consumes same-second readiness');
    $o->probe(true,NOW);check($l->acquire($o,NOW)==='active','fresh probe after contention');$l->release();
    $o->probe(true,NOW);$block=take($x->guardPath());check($l->acquire($o,NOW)==='busy','publication guard contention explicit');
    check(freeLock($x->nominalPath()),'guard contention leaves nominal free');fclose($block);
    check($l->acquire($o,NOW)==='probe_unconfirmed','guard busy consumes probe');
    $o->probe(true,NOW);mkdir($x->metadataPath(),0700);
    check(raises(fn()=> $l->acquire($o,NOW),'dynamic_intent_storage_error'),'storage failure propagates');rmdir($x->metadataPath());
    check($l->ownedPublication()===null&&freeLock($x->nominalPath()),'failed publication cleans up');
    check($l->acquire($o,NOW)==='probe_unconfirmed','failed publication cannot reuse readiness');
    foreach([obs($r,'stage_historical'),obs($r,'terminal_historical','dry_run'),obs($r,'terminal_historical','productive',2),new ServiceObserver($r,'other-location',1,'terminal_historical','productive')] as $i=>$wrong){$wrong->probe(true,NOW);check(raises(fn()=> $l->acquire($wrong,NOW),'dynamic_publication_scope_mismatch'),'wrong scope '.$i.' denied');}
    check($l->ownedPublication()===null,'scope mismatch leaves no owner');
    $o=obs($r);$o->flush();check($l->acquire($o,NOW)==='observer_closed','closed observer cannot publish');
    $r=root();mkdir($r.'/coordination',0700);seed($r,NOW-900);$o=obs($r);$l=life($r);$o->probe(true,NOW);
    check($l->acquire($o,NOW)==='active'&&$l->ownedPublication()['expires_at']===NOW+1,'freshness cap shorter than TTL');
    check($l->status(NOW+1)==='invalidated','freshness cap enforced locally');$l->release();
    $o->probe(true,NOW+1);check($l->acquire($o,NOW+1)==='active','stale memory can publish nominal intent');
    check($l->ownedPublication()['decision']['promotion_level']===0,'stale memory never promotes');
    $x=intent($r);unset($l);check($x->inspect('productive',NOW+1)['status']==='inactive'&&freeLock($x->nominalPath()),'destructor releases ownership');
    foreach(ServiceMemory::LANES as $lane)foreach(ServiceMemory::MODES as $mode){$o=obs($r,$lane,$mode,2);$l=life($r,$lane,$mode,2);$o->probe(true,NOW);$x=intent($r,$lane,2);check($l->acquire($o,NOW)==='active','publish '.$lane.' '.$mode);check($x->inspect($mode,NOW)['metadata']===$l->ownedPublication(),'owner metadata '.$lane.' '.$mode);$l->release();check(freeLock($x->nominalPath()),'release '.$lane.' '.$mode);}
    $x=intent($r);$a=LaneIntentLease::tryNominal(fn()=>take($x->nominalPath()));check($a->ownedPublication()===null,'nominal adapter has no dynamic publication');$a->close();
    echo "\n========== D5B3A PUBLICATION LIFECYCLE QA SUMMARY ==========\nAssertions passed: $n\nRESULT: PASS\n";
} catch(Throwable $e){fwrite(STDERR,$e->getMessage()."\n");$rc=1;}finally{unset($l,$a);foreach(array_reverse($roots) as $r)clean($r);}exit($rc);
