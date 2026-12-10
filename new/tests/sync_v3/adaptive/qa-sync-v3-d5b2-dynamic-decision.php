<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(403);exit(2);}
$repo=realpath($argv[1]??dirname(__DIR__,4));if($repo===false||$argc>2)exit(2);
require_once $repo.'/new/lib/sync_v3/service_observer.php';
require_once $repo.'/new/lib/sync_v3/lane_intent_lease.php';
require_once $repo.'/new/lib/sync_v3/service_audit.php';
use SyncV3\{ServiceObserver,ServiceMemoryStore,ServiceMemoryAudit,ServiceMemory,AdaptiveRuntimeConfig,DynamicIntent,LaneIntentLease};
const LOC='qa-d5b2';const NOW=2000000000;
$n=0;$rc=0;$roots=[];
function check(bool $ok,string $label):void {global $n;if(!$ok)throw new RuntimeException('FAIL: '.$label);++$n;echo "PASS | $label\n";}
function root():string {global $roots;$r=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sync-v3-d5b2-'.bin2hex(random_bytes(8));if(!mkdir($r,0700))throw new RuntimeException('fixture_root');$roots[]=$r;return $r;}
function clean(string $p):void {foreach(new FilesystemIterator($p,FilesystemIterator::SKIP_DOTS) as $f){if($f->isDir()&&!$f->isLink())clean($f->getPathname());else unlink($f->getPathname());}rmdir($p);}
function obs(string $r,string $lane='terminal_historical',string $mode='productive',int $project=1):ServiceObserver {return new ServiceObserver($r,LOC,$project,$lane,$mode);}
function store(string $r,string $lane='terminal_historical',string $mode='productive',int $project=1):ServiceMemoryStore {return new ServiceMemoryStore($r,LOC,$project,$lane,$mode);}
function cfg(array $over=[]):array {return array_replace(['adaptive_priority_enabled'=>true,'demand_aware_admission'=>true,'service_memory_enabled'=>true],$over);}
function decision(ServiceObserver $o,int $at=NOW,array $over=[]):array {return $o->prepareAdaptiveDecision(cfg($over),$at);}
function seed(ServiceMemoryStore $s,int $end=NOW-300):array {for($t=NOW-3600;$t<=$end;$t+=300)$state=$s->observe($t,true);return $state;}
function nominal(array $d,string $status,int $p=4):bool {return $d['status']==='prepared'&&$d['memory_status']===$status&&$d['decision']['effective_priority']===$p&&$d['decision']['promotion_level']===0&&$d['decision']['urgency_milli']===0;}
function aligned():array {return ['decision'=>'already_aligned','fully_synced'=>true,'operations_planned'=>0,'operations_not_attempted'=>0,'writes_succeeded'=>0,'writes_failed'=>0,'operations_simulated'=>0,'results'=>[],'stop_reason'=>null,'http'=>null];}
function raises(callable $fn,string $reason):bool {try{$fn();return false;}catch(Throwable $e){return $e->getMessage()===$reason;}}
function fingerprint(string $p):array {return [hash_file('sha256',$p),filemtime($p),filesize($p)];}
try {
    $r=root();$o=obs($r);
    check($o->prepareAdaptiveDecision([],NOW)===['status'=>'disabled','memory_status'=>'not_read','decision'=>null],'legacy missing flag disabled');
    check($o->prepareAdaptiveDecision(cfg(['adaptive_priority_enabled'=>false]),NOW)['status']==='disabled','explicit flag disabled');
    check(!file_exists($r.'/service-memory'),'disabled does not create storage');
    check(decision($o)['status']==='probe_unconfirmed','no probe no decision');
    $o->probe(false,NOW);check(decision($o)['decision']===null,'idle never publishes');
    $o->probe(null,NOW);check(decision($o)['decision']===null,'unknown never publishes');
    $o->probe(true,NOW);check(decision($o,NOW+1)['decision']===null,'old probe is not current');
    check(decision($o,NOW-1)['decision']===null,'future probe is not current');
    check(nominal(decision($o),'buffered_reset'),'intervening idle suppresses old age');
    $fresh=obs($r);$fresh->probe(true,NOW);$d=decision($fresh);
    check(nominal($d,'missing'),'missing state nominal');
    check($d['decision']['memory_revision']===null&&$d['decision']['reason']==='memory_unavailable','no fabricated revision');
    check(!file_exists($r.'/service-memory'),'read-only missing state creates no directory');
    $fresh->probe(null,NOW);check(decision($fresh)['decision']===null,'unknown supersedes same-second true');
    $fresh->probe(true,NOW);$fresh->recordCommitted(aligned(),NOW);check(decision($fresh)['decision']===null,'record invalidates same-second readiness');
    $fresh->probe(true,NOW);check(nominal(decision($fresh),'buffered_reset'),'buffered service veto after fresh probe');
    check(!file_exists($r.'/service-memory'),'veto does not read or create storage');
    check(raises(fn()=>decision($fresh,0),'invalid_adaptive_clock'),'invalid preparation clock rejected');
    check(raises(fn()=>decision($fresh,NOW,['service_memory_enabled'=>false]),'adaptive_priority_requires_memory_and_demand'),'dependency validation reused');
    check(raises(fn()=>decision($fresh,NOW,['adaptive_priority_enabled'=>null]),'invalid_adaptive_priority_flag'),'explicit null invalid');
    $r=root();$s=store($r);$state=seed($s);$before=fingerprint($s->path());$lockBefore=fingerprint($s->path().'.lock');
    $o=obs($r);$o->probe(true,NOW);$d=decision($o);$env=$d['decision'];
    check($d['status']==='prepared'&&$d['memory_status']==='present','committed memory read');
    check($env['effective_priority']===2&&$env['nominal_priority']===4&&$env['promotion_level']===2,'aged P4 reaches P2');
    check($env['memory_revision']===$state['revision'],'uses actual persisted revision');
    check($env['unserved_demand_seconds']===3600&&$env['demand_freshness_seconds']===300,'probe does not fabricate refreshed memory');
    check($env['as_of_epoch']===NOW&&$env['runnable']===true,'exact certified probe time');
    check($env['review_only']===null,'review status not invented');
    check(decision($o)===$d,'repeat preparation deterministic');
    check(fingerprint($s->path())===$before&&fingerprint($s->path().'.lock')===$lockBefore,'preparation does not modify state or lock');
    check($s->load()===$state,'memory unchanged before flush');
    $coord=$r.'/coordination';mkdir($coord,0700);
    $lease=LaneIntentLease::tryDynamic($coord,LOC,1,'terminal_historical',$env,NOW);
    check($lease!==null,'real D2 accepts prepared envelope');
    $intent=new DynamicIntent($coord,LOC,1,'terminal_historical');
    check($intent->inspect('productive',NOW)['status']==='active','D2 active generation');
    check($intent->inspect('dry_run',NOW)['status']==='other_mode','generation retains mode');
    $lease->close();check($intent->inspect('productive',NOW)['status']!=='active','lease closes generation');
    $f=$o->flush();check($f['status']==='persisted'&&$f['observations_persisted']===1,'normal flush commits only actual probe');
    check($s->load()['revision']===$state['revision']+1,'no extra revisions from preparation');
    check(decision($o)['status']==='observer_closed','closed observer cannot prepare');
    check($o->flush()===$f,'flush idempotent after preparation');
    // Current memory is scoped by project, lane and mode. All four priorities
    // must produce valid D2 envelopes without borrowing another scope's age.
    foreach(ServiceMemory::LANES as $i=>$lane) foreach(ServiceMemory::MODES as $mode) {
        $s=store($r,$lane,$mode,2);$st=seed($s);$o=obs($r,$lane,$mode,2);$o->probe(true,NOW);$d=decision($o);$e=$d['decision'];
        check($d['memory_status']==='present'&&$e['project_id']===2&&$e['lane']===$lane&&$e['mode']===$mode,'scope '.$lane.' '.$mode);
        check($e['nominal_priority']===$i+1&&$e['effective_priority']===min($i+1,2),'priority floor '.$lane.' '.$mode);
        check($e['memory_revision']===$st['revision'],'durable revision '.$lane.' '.$mode);
        $lease=LaneIntentLease::tryDynamic($coord,LOC,2,$lane,$e,NOW);check($lease!==null,'publishable '.$lane.' '.$mode);$lease->close();
    }
    foreach([['stage_historical','productive',1],['terminal_historical','dry_run',1],['terminal_historical','productive',3]] as [$lane,$mode,$project]) {
        $o=obs($r,$lane,$mode,$project);$o->probe(true,NOW);$d=decision($o);
        check(nominal($d,'missing',array_search($lane,ServiceMemory::LANES,true)+1),'no age borrowed '.$lane.' '.$mode.' '.$project);
    }
    $r=root();$s=store($r);$st=seed($s,NOW-900);$o=obs($r);$o->probe(true,NOW);$d=decision($o);
    check($d['decision']['promotion_level']===2&&$d['decision']['demand_freshness_seconds']===900,'freshness boundary inclusive');
    $o=obs($r);$o->probe(true,NOW+1);$d=decision($o,NOW+1);
    check(nominal($d,'present')&&$d['decision']['reason']==='stale_demand','stale memory never extended by current probe');
    $s->observe(NOW,true);$o=obs($r);$o->probe(true,NOW);$d=decision($o,NOW,['adaptive_priority_thresholds'=>['stage_daily'=>300,'terminal_daily'=>300,'stage_historical'=>900,'terminal_historical'=>86400]]);
    check(nominal($d,'present')===false&&$d['decision']['promotion_level']===0&&$d['decision']['reason']==='below_threshold','custom threshold applied without promotion');
    $s->observe(NOW+1,false);$o=obs($r);$o->probe(true,NOW+2);$d=decision($o,NOW+2);
    check(nominal($d,'present')&&$d['decision']['reason']==='new_demand','persisted idle means new episode');
    $s->observe(NOW+3,true);$s->observe(NOW+4,null,true);$o=obs($r);$o->probe(true,NOW+5);$d=decision($o,NOW+5);
    check(nominal($d,'present')&&$d['decision']['reason']==='awaiting_confirmation','durable service resets urgency');
    $o=obs($r);$o->probe(true,NOW);check(nominal(decision($o),'newer_than_snapshot'),'future persisted memory veto');
    $o=obs($r);$o->probe(true,NOW);$o->probe(true,NOW+5);check(nominal(decision($o,NOW+5),'buffer_conflict'),'stale first buffered event veto');
    $r=root();$s=store($r);$st=seed($s);$o=obs($r);$o->probe(true,NOW-2);$o->recordCommitted(aligned(),NOW-1);$o->probe(true,NOW);
    check(nominal(decision($o),'buffered_reset'),'unflushed service cannot inherit promotion');
    check($s->load()===$st,'buffered effective evidence not committed early');
    $f=$o->flush();check($f['observations_persisted']===3&&$s->load()['last_effective_service_at']===NOW-1,'normal flush preserves ordered evidence');
    $o=obs($r);$o->probe(true,NOW+1);$d=decision($o,NOW+1);
    check(nominal($d,'present')&&$d['decision']['unserved_demand_seconds']===1,'new invocation sees newly confirmed wait');
    $o=obs($r);$o->probe(true,NOW+3);$o->probe(true,NOW+2);check(decision($o,NOW+2)['decision']===null,'failed probe capture cannot certify');
    $o->probe(true,NOW+4);check(nominal(decision($o,NOW+4),'capture_error'),'prior capture error veto');
    check($o->flush()['status']==='capture_error','capture error not erased by preparation');
    $o=obs($r);$o->probe(true,NOW+4);$fp=fopen($s->path().'.lock','c+b');if(!$fp||!flock($fp,LOCK_EX|LOCK_NB))throw new RuntimeException('fixture_lock');
    try {check(nominal(decision($o,NOW+4),'lock_busy'),'busy memory degrades to nominal without blocking');} finally {flock($fp,LOCK_UN);fclose($fp);}
    $path=$s->path();$raw=file_get_contents($path);file_put_contents($path,'{corrupt');
    check(nominal(decision($o,NOW+4),'invalid_state'),'corrupt memory veto');
    check(file_get_contents($path)==='{corrupt','invalid state not rewritten');
    file_put_contents($path,str_repeat('x',65537));check(nominal(decision($o,NOW+4),'invalid_state'),'oversize state veto');
    file_put_contents($path,$raw);unlink($path.'.lock');check(nominal(decision($o,NOW+4),'storage_error'),'state without sidecar veto');
    check(!file_exists($path.'.lock'),'missing sidecar not silently created');
    unlink($path);check(nominal(decision($o,NOW+4),'missing'),'missing state after removal');
    check(!file_exists($path)&&!file_exists($path.'.lock'),'read-only leaves both absent');
    check(ServiceMemoryAudit::readScope($r,LOC,1,'terminal_historical','productive')===['status'=>'missing','state'=>null],'single-scope reader consistent');
    check(raises(fn()=>ServiceMemoryAudit::readScope($r,LOC,1,'bad','productive'),'invalid_service_memory_scope'),'single-scope rejects invalid lane');
    check(raises(fn()=>AdaptiveRuntimeConfig::assertRuntimeDisabled(cfg()),'adaptive_priority_runtime_not_integrated'),'D5a activation barrier intact');
} catch(Throwable $e) {fwrite(STDERR,$e->getMessage().PHP_EOL);$rc=1;}
finally {foreach($roots as $r)if(is_dir($r))clean($r);}
echo "\n========== D5B2 DYNAMIC DECISION QA SUMMARY ==========\nAssertions passed: $n\nRESULT: ".($rc===0?'PASS':'FAIL')."\n";exit($rc);
