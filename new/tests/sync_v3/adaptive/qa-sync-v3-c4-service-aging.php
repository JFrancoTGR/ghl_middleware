<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(403);exit; }
use SyncV3\{ServiceMemory,ServiceMemoryStore,ServiceObserver,ServiceAging};
$repo=$argv[1]??dirname(__DIR__,4);
require_once $repo.'/new/lib/sync_v3/service_aging.php';
require_once $repo.'/new/lib/sync_v3/service_observer.php';
const LOC='qa-c4';
const LANE='stage_historical';
const AT=1796832000;
$passed=0;
function check(bool $ok,string $label):void
{global $passed;if(!$ok)throw new RuntimeException('FAIL: '.$label);++$passed;echo 'PASS '.$label.PHP_EOL;}
function rejects(callable $fn,string $reason,string $label):void
{try{$fn();}catch(Throwable $e){check($e->getMessage()===$reason,$label.' ('.$e->getMessage().')');return;}throw new RuntimeException('FAIL: '.$label.' accepted');}
function initial():array {return ServiceMemory::initial(LOC,1,LANE,'productive');}
function observe(array $s,int $offset,?bool $d,bool $effective=false):array
{return ServiceMemory::observe($s,LOC,1,LANE,'productive',AT+$offset,$d,$effective);}
function ages(array $s,int $offset):array
{return ServiceAging::evaluate($s,LOC,1,LANE,'productive',AT+$offset);}
function expectAges(array $s,int $offset,?int $service,?int $demand,?int $wait,?int $observation,?int $freshness,string $status,bool $await,string $label):void
{
    $a=ages($s,$offset);
    foreach (['service_age_seconds'=>$service,'demand_age_seconds'=>$demand,'unserved_demand_seconds'=>$wait,
        'observation_age_seconds'=>$observation,'demand_freshness_seconds'=>$freshness,'demand_status'=>$status,
        'awaiting_demand_confirmation'=>$await] as $key=>$v) check($a[$key]===$v,$label.' / '.$key);
}
function legacy(array $s):array {unset($s['runnable_since_at'],$s['unserved_since_at']);$s['schema']=1;return $s;}
function cleanup(string $dir):void
{if(!is_dir($dir))return;foreach(new FilesystemIterator($dir,FilesystemIterator::SKIP_DOTS) as $e){if($e->isDir()&&!$e->isLink())cleanup($e->getPathname());else unlink($e->getPathname());}rmdir($dir);}
$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sync-v3-c4-'.bin2hex(random_bytes(8));
$exit=0;
try {
    check(ServiceMemory::DEMAND_MAX_GAP_SECONDS===900,'fixed observation horizon, not priority threshold');
    $s=initial();check($s['schema']===2&&$s['runnable_since_at']===null&&$s['unserved_since_at']===null,'initial schema 2');
    expectAges($s,0,null,null,null,null,null,'unknown',false,'never observed');
    $s=observe($s,0,true);
    check($s['runnable_since_at']===AT&&$s['unserved_since_at']===AT,'first runnable establishes both clocks');
    expectAges($s,0,null,0,0,0,0,'runnable',false,'new demand not never');
    $s=observe($s,300,true);
    expectAges($s,600,null,600,600,300,300,'runnable',false,'repeated demand preserves waiting');
    $s=observe($s,600,true);
    $s=observe($s,605,null,true);
    check($s['runnable_since_at']===AT&&$s['unserved_since_at']===null,'effective service closes only wait episode');
    expectAges($s,700,95,700,null,95,100,'runnable',true,'remaining demand not yet confirmed');
    $s=observe($s,900,true);
    expectAges($s,1000,395,1000,100,100,100,'runnable',false,'new wait after renewed probe');
    $s=observe($s,1200,false);
    check($s['runnable_since_at']===null&&$s['unserved_since_at']===null,'idle closes both demand clocks');
    expectAges($s,1500,895,null,null,300,300,'idle',false,'idle does not age into priority');
    $s=observe($s,1500,true);
    expectAges($s,1560,955,60,60,60,60,'runnable',false,'old service age does not backdate new demand');
    expectAges($s,2400,1795,900,900,900,900,'runnable',false,'freshness boundary inclusive');
    expectAges($s,2401,1796,null,null,901,901,'stale',false,'stale demand suppresses both ages');
    $before=$s;
    $s=observe($s,2401,true);
    check($s['runnable_since_at']===AT+2401&&$s['unserved_since_at']===AT+2401,'gap starts new episode');
    expectAges($s,2410,1805,9,9,9,9,'runnable',false,'renewed evidence never inherits stale age');
    $s=observe($s,3301,true);
    check($s['runnable_since_at']===AT+2401&&$s['unserved_since_at']===AT+2401,'exact gap boundary retains episode');
    $s=observe($s,3301,null,true);
    check($s['unserved_since_at']===null,'same second service after probe closes episode');
    $s=observe($s,3301,true);
    expectAges($s,3301,0,900,0,0,0,'runnable',false,'same second subsequent probe opens episode');
    $s=observe($s,3301,true,true);
    expectAges($s,3301,0,900,null,0,0,'runnable',true,'combined event service wins');
    rejects(fn()=>ages($s,3300),'service_aging_invalid_clock','regressed reading clock rejected');
    rejects(fn()=>ServiceAging::evaluate(initial(),LOC,1,LANE,'productive',0),'service_aging_invalid_clock','invalid epoch rejected');
    rejects(fn()=>observe($s,3300,true),'service_memory_stale_observation','regressed writing clock rejected');
    $only=observe(initial(),0,null,true);
    expectAges($only,1000,1000,null,null,1000,null,'unknown',false,'service alone does not infer demand');
    $idle=observe(initial(),0,false);
    expectAges($idle,901,null,null,null,901,901,'stale',false,'old idle is also stale');
    $idle=observe($idle,1000,null,true);
    expectAges($idle,1000,0,null,null,0,1000,'stale',false,'new service does not freshen old demand');
    $across=observe(initial(),0,true);
    for($t=300;$t<=90000;$t+=300)$across=observe($across,$t,true);
    expectAges($across,90000,null,90000,90000,0,0,'runnable',false,'demand can persist across day rollover');
    $copy=$across;ages($across,90001);check($copy===$across,'pure projection does not mutate state');
    // Validate the new fields, including contradictory service and demand evidence.
    $valid=observe(observe(observe(initial(),0,true),100,null,true),200,true);
    foreach ([['runnable_since_at',null],['runnable_since_at','123'],['runnable_since_at',AT-1],
        ['runnable_since_at',AT+201],['runnable_since_at',false],['unserved_since_at',null],
        ['unserved_since_at',AT+99],['unserved_since_at',AT+201],['unserved_since_at',false]] as [$k,$v]) {
        $bad=$valid;$bad[$k]=$v;rejects(fn()=>ages($bad,300),'invalid_service_memory_aging','invalid '.$k.' '.json_encode($v));
    }
    $bad=observe($valid,300,false);$bad['runnable_since_at']=AT;
    rejects(fn()=>ages($bad,300),'invalid_service_memory_aging','idle with active start rejected');
    $bad=$valid;unset($bad['unserved_since_at']);rejects(fn()=>ages($bad,300),'invalid_service_memory_fields','missing aging field');
    rejects(fn()=>ServiceAging::evaluate($valid,LOC,2,LANE,'productive',AT+300),'invalid_service_memory_scope','wrong project');
    rejects(fn()=>ServiceAging::evaluate($valid,LOC,1,LANE,'dry_run',AT+300),'invalid_service_memory_scope','wrong mode');
    // Migration is conservative and retains the original document until a valid write.
    if(!mkdir($root,0700))throw new RuntimeException('QA root creation failed');
    $store=new ServiceMemoryStore($root,LOC,1,LANE,'productive');$path=$store->path();
    $old=legacy($valid);$bytes=json_encode($old,JSON_THROW_ON_ERROR);file_put_contents($path,$bytes);
    $up=$store->load();check($up['schema']===2&&$up['revision']===$old['revision'],'legacy loaded with unchanged revision');
    check(legacy($up)===$old,'all original fields preserved');
    check($up['runnable_since_at']===AT+200&&$up['unserved_since_at']===AT+200,'legacy age begins at latest proven probe');
    check(file_get_contents($path)===$bytes,'legacy load is read-only');
    rejects(fn()=>$store->observe(AT+199,true),'service_memory_stale_observation','legacy stale write rejected');
    check(file_get_contents($path)===$bytes,'legacy rejected update preserves bytes');
    $up=$store->observe(AT+300,true);check($up['revision']===$old['revision']+1&&$up['runnable_since_at']===AT+200,'valid event preserves migrated episode');
    check(json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR)===$up,'schema 2 committed atomically');
    foreach ([$only,$idle,$s,observe(observe(initial(),0,true),0,null,true),initial(),$before] as $i=>$original) {
        $v1=legacy($original);$v2=ServiceMemory::upgrade($v1,LOC,1,LANE,'productive');
        check(legacy($v2)===$v1,'migration preserves original case '.$i);
        check($v2['runnable_since_at']===($v1['demand_state']==='runnable'?$v1['demand_observed_at']:null),'conservative demand origin case '.$i);
        $wait=$v1['demand_state']==='runnable'&&($v1['last_effective_service_at']===null||$v1['last_effective_service_at']<$v1['demand_observed_at'])?$v1['demand_observed_at']:null;
        check($v2['unserved_since_at']===$wait,'conservative waiting origin case '.$i);
    }
    $old['extra_field']=true;file_put_contents($path,json_encode($old));$badBytes=file_get_contents($path);
    rejects(fn()=>$store->load(),'invalid_service_memory_fields','legacy extra field rejected');
    rejects(fn()=>$store->observe(AT+400,true),'invalid_service_memory_fields','invalid legacy not overwritten');
    check(file_get_contents($path)===$badBytes,'invalid legacy bytes preserved');
    file_put_contents($path,json_encode($up));$beforeBytes=file_get_contents($path);
    rejects(fn()=>$store->observeBatch([['at'=>AT+400,'runnable'=>false,'effective_service'=>false],['at'=>AT+399,'runnable'=>true,'effective_service'=>false]]),'service_memory_stale_observation','invalid batch rejected as a whole');
    check(file_get_contents($path)===$beforeBytes,'rollback leaves both clocks unchanged');
    // Integration with C3a observer, without any API or coordinator dependency.
    $aligned=['decision'=>'already_aligned','fully_synced'=>true,'operations_planned'=>0,'operations_not_attempted'=>0,
        'writes_succeeded'=>0,'writes_failed'=>0,'operations_simulated'=>0,'results'=>[],'stop_reason'=>null,'http'=>null];
    $o=new ServiceObserver($root,LOC,1,LANE,'productive');$o->probe(true,AT+400);$o->recordCommitted($aligned,AT+401);
    $o->recordCommitted(array_replace($aligned,['decision'=>'identity_conflict','fully_synced'=>false]),AT+402);$o->probe(null,AT+403);
    $r=$o->flush();$state=$store->load();
    check($r['status']==='persisted'&&$r['observations_persisted']===2,'observer credits only probe and verified service');
    check($state['unserved_since_at']===null&&$state['last_observed_at']===AT+401,'diagnostics do not advance clocks');
    check($r===$o->flush()&&$store->load()===$state,'double flush preserves state');
    $dry=new ServiceObserver($root,LOC,1,LANE,'dry_run');$dry->probe(true,AT+500);$dry->flush();
    $dryStore=new ServiceMemoryStore($root,LOC,1,LANE,'dry_run');$dryState=$dryStore->load();
    $a=ServiceAging::evaluate($dryState,LOC,1,LANE,'dry_run',AT+510);
    check($a['unserved_demand_seconds']===10&&$a['service_age_seconds']===null,'dry run has separate ages');
    check($store->load()===$state,'dry-run age cannot mutate productive state');
    $o=new ServiceObserver($root,LOC,1,LANE,'productive');$o->probe(true,AT+700);$r=$o->flush();
    check($r['status']==='persisted'&&$store->load()['unserved_since_at']===AT+700,'next committed probe restarts waiting');
    expectAges($store->load(),800,399,600,100,100,100,'runnable',false,'persisted episode survives observer restart');
    echo "\n========== C4 SERVICE AGING QA SUMMARY ==========\nAssertions passed: $passed\nRESULT: PASS\n";
} catch(Throwable $e) {fwrite(STDERR,$e->getMessage().PHP_EOL);$exit=1;}
finally {cleanup($root);}
exit($exit);
