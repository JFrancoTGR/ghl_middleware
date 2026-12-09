<?php
declare(strict_types=1);

use SyncV3\ServiceObserver;
use SyncV3\ServiceMemoryStore;

$repo=$argv[1]??dirname(__DIR__,4);
require_once $repo.'/new/lib/sync_v3/service_observer.php';
const LOCATION='qa-c3a';
const AT=1796832000;
function observer(string $root,string $mode='productive',int $project=1,string $lane='stage_historical',?callable $clock=null):ServiceObserver
{ return new ServiceObserver($root,LOCATION,$project,$lane,$mode,$clock); }
function store(string $root,string $mode='productive',int $project=1,string $lane='stage_historical'):ServiceMemoryStore
{ return new ServiceMemoryStore($root,LOCATION,$project,$lane,$mode); }
function record(string $decision,array $overrides=[]):array
{ return array_replace(['decision'=>$decision,'fully_synced'=>false,'operations_planned'=>0,'operations_not_attempted'=>0,'writes_succeeded'=>0,'writes_failed'=>0,'operations_simulated'=>0,'results'=>[],'stop_reason'=>null,'http'=>null],$overrides); }
function event(int $at,?bool $runnable,bool $effective=false):array
{ return ['at'=>$at,'runnable'=>$runnable,'effective_service'=>$effective]; }
if (($argv[2]??'')==='--busy-child') {
    $o=observer($argv[3]);$o->probe(true,AT+100);$r=$o->flush();
    if ($r['status']!=='lock_busy'||$r['observations_persisted']!==0||$r!==$o->flush()) exit(1);
    echo "CHILD PASS\n";exit(0);
}
$passed=0;
function check(bool $ok,string $label):void
{ global $passed;if (!$ok) throw new RuntimeException('FAIL: '.$label);++$passed;echo 'PASS '.$label.PHP_EOL; }
function rejects(callable $f,string $reason,string $label):void
{
    try { $f(); } catch (Throwable $e) { check($e->getMessage()===$reason,$label);return; }
    throw new RuntimeException('FAIL: '.$label.' accepted invalid input');
}
function cleanup(string $dir):void
{
    if (!is_dir($dir)) return;
    foreach (new FilesystemIterator($dir,FilesystemIterator::SKIP_DOTS) as $entry) {
        if ($entry->isDir()&&!$entry->isLink()) cleanup($entry->getPathname());else unlink($entry->getPathname());
    }
    rmdir($dir);
}
$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sync-v3-c3a-'.bin2hex(random_bytes(8));
$exit=0;
$aligned=record('already_aligned',['fully_synced'=>true]);
$changed=record('changed',['fully_synced'=>true,'operations_planned'=>1,'writes_succeeded'=>1,
    'results'=>[['action'=>'stage','decision'=>'acknowledged','attempted'=>true,'reason'=>'write_acknowledged','http'=>200]]]);
$simulated=record('dry_run_planned',['operations_planned'=>1,'operations_simulated'=>1,
    'results'=>[['action'=>'stage','decision'=>'simulated','attempted'=>false,'reason'=>'dry_run','http'=>0]]]);
try {
    if (!mkdir($root,0700)) throw new RuntimeException('QA root creation failed');
    $o=observer($root);
    check(!is_dir($root.'/service-memory'),'construction does not touch disk');
    $o->probe(null,AT-1);
    $o->recordCommitted(record('identity_conflict'),AT);
    $o->recordCommitted(record('protected_status'),AT);
    $o->recordCommitted(record('pending',['stop_reason'=>'priority_yield']),AT);
    $o->recordCommitted(record('verification_required'),AT);
    check(!is_dir($root.'/service-memory'),'ineffective and unknown evidence has no disk I/O');
    $r=$o->flush();
    check($r['status']==='no_evidence','no evidence status');
    check($r['observations_captured']===0&&$r['observations_persisted']===0&&$r['revision']===null,'no fake event or revision');
    check($r['evidence_counts']===['demand_unknown'=>1,'protected'=>1,'resource_deferred'=>1,'review_required'=>1,'verification_pending'=>1],'diagnostics include ineffective evidence');
    check(!is_dir($root.'/service-memory'),'no evidence does not create storage');
    $o->probe(true,AT+1);check($o->flush()===$r,'closed observer is idempotent');
    $o=observer($root);
    $o->probe(true,AT);$o->recordCommitted($aligned+['contact'=>['email'=>'sensitive@example.invalid']],AT+1);
    $o->recordCommitted($changed,AT+2);$o->probe(null,AT+3);$o->probe(false,AT+4);
    check(!is_dir($root.'/service-memory'),'probe and committed evidence buffered in memory only');
    $r=$o->flush();
    check($r['status']==='persisted','valid batch persists');
    check($r['observations_captured']===4&&$r['observations_persisted']===4&&$r['revision']===4,'only four persistable events counted');
    check($r['capture_errors']===0,'no capture error');
    check($r['evidence_counts']===['demand_idle'=>1,'demand_runnable'=>1,'demand_unknown'=>1,'verified_aligned'=>1,'verified_changed'=>1],'classification counters fixed');
    $s=store($root);$state=$s->load();
    check($state['first_observed_at']===AT&&$state['last_observed_at']===AT+4,'batch chronology');
    check($state['demand_state']==='idle'&&$state['demand_observed_at']===AT+4,'latest demand preserved');
    check($state['last_effective_service_at']===AT+2,'idle does not erase service');
    check(strpos(json_encode([$r,$state]),'sensitive@example.invalid')===false,'no engine payload leaked');
    check($o->flush()===$r&&$s->load()===$state,'double flush does not double commit');
    $o=observer($root,'productive',1,'stage_historical',static fn():int=>AT+5);
    $o->recordCommitted($aligned);$r=$o->flush();$state=$s->load();
    check($r['revision']===5&&$state['last_effective_service_at']===AT+5,'injected clock applied to committed record');
    check($state['demand_state']==='idle'&&$state['demand_observed_at']===AT+4,'service alone does not refresh demand');
    $o=observer($root,'dry_run');$o->probe(true,AT+10);$o->recordCommitted($simulated,AT+11);$o->recordCommitted($aligned,AT+12);
    $r=$o->flush();$dry=store($root,'dry_run')->load();
    check($r['evidence_counts']['simulated']===1&&$r['observations_persisted']===2,'dry-run simulation excluded');
    check($dry['last_effective_service_at']===AT+12&&$dry['revision']===2,'dry-run verified read stored only in own scope');
    check($s->load()===$state,'dry-run leaves productive untouched');
    $o=observer($root,'productive',2,'terminal_historical');$o->probe(true,AT+15);$r=$o->flush();
    check($r['revision']===1&&store($root,'productive',2,'terminal_historical')->load()['demand_state']==='runnable','another project/lane isolated');
    check($s->load()===$state,'another lane leaves original unchanged');
    $o=observer($root);$o->probe(true,AT+20);$o->recordCommitted($aligned,AT+19);$r=$o->flush();
    check($r['status']==='capture_error'&&$r['capture_errors']===1&&$r['observations_persisted']===0,'clock regression in buffer rejects whole batch');
    check($s->load()===$state,'regressed buffer preserves persisted state');
    foreach ([static fn()=>0,static fn()=>'invalid',static function(){throw new RuntimeException('private-path');}] as $clock) {
        $o=observer($root,'productive',1,'stage_historical',$clock);$o->probe(true);$r=$o->flush();
        check($r['status']==='capture_error'&&$r['capture_errors']===1,'invalid or throwing clock contained');
        check(strpos(json_encode($r),'private-path')===false&&$s->load()===$state,'clock failure does not leak or overwrite');
    }
    $o=observer($root);$o->probe(true,AT+3);$o->recordCommitted($aligned,AT+30);$r=$o->flush();
    check($r['status']==='stale_observation'&&$r['observations_persisted']===0,'stale first observation does not redate later events');
    check($s->load()===$state,'stale batch leaves newer memory intact');
    foreach ([[],[event(AT+30,true),event(AT+31,null)], [event(AT+30,true),event(AT+29,false)],
        [['at'=>AT+30,'runnable'=>'yes','effective_service'=>false]], [event(AT+30,true)+['extra'=>1]],
        [event(AT+30,true),['at'=>AT+31,'effective_service'=>true]], [2=>event(AT+30,true)],
        array_fill(0,1025,event(AT+30,true))] as $i=>$invalid) {
        $reason=['invalid_service_memory_batch','invalid_service_memory_observation','service_memory_stale_observation','invalid_service_memory_batch_event','invalid_service_memory_batch_event','invalid_service_memory_batch_event','invalid_service_memory_batch','invalid_service_memory_batch'][$i];
        rejects(fn()=>$s->observeBatch($invalid),$reason,'invalid batch '.$i.' rejected');
        check($s->load()===$state,'invalid batch '.$i.' atomic rollback');
    }
    $next=$s->observeBatch([event(AT+30,true),event(AT+30,null,true),event(AT+30,false)]);
    check($next['revision']===8&&$next['last_effective_service_at']===AT+30,'equal-second events retained');
    check($next['demand_state']==='idle'&&$next['demand_observed_at']===AT+30,'equal-second commit order');
    $state=$next;
    $path=$s->path();$good=file_get_contents($path);file_put_contents($path,'{');
    $o=observer($root);$o->probe(true,AT+40);$r=$o->flush();
    check($r['status']==='storage_error'&&$r['observations_persisted']===0,'corrupt state isolated');
    check(file_get_contents($path)==='{','corruption not silently reset');file_put_contents($path,$good);
    $o=observer($root.'/missing');$o->probe(true,AT+40);$r=$o->flush();
    check($r['status']==='storage_error'&&$r['revision']===null,'missing private root isolated');
    check(!file_exists($root.'/missing'),'missing root not fabricated');
    $o=observer($root,'productive',3);for ($i=0;$i<1024;++$i) $o->probe(true,AT+50);
    $r=$o->flush();check($r['status']==='persisted'&&$r['revision']===1024&&$r['observations_persisted']===1024,'bounded maximum batch persists');
    $o=observer($root,'productive',4);for ($i=0;$i<1025;++$i) $o->probe(true,AT+50);
    $r=$o->flush();check($r['status']==='capture_error'&&$r['observations_persisted']===0,'overflow batch fails closed');
    check(!file_exists(store($root,'productive',4)->path()),'overflow creates no state document');
    $lock=fopen($path.'.lock','c+b');if ($lock===false||!flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('QA lock setup failed');
    try {
        $pipes=[];$p=proc_open([PHP_BINARY,__FILE__,$repo,'--busy-child',$root],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,null,['bypass_shell'=>true]);
        if (!is_resource($p)) throw new RuntimeException('QA proc_open failed');
        fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($p);
        check($code===0&&trim($out)==='CHILD PASS'&&trim($err)==='','separate process lock contention isolated');
    } finally { flock($lock,LOCK_UN);fclose($lock); }
    check($s->load()===$state,'lock busy preserves prior state');
    check(glob(dirname($path).'/.service-memory-*')===[],'no abandoned temporary write file');
    $o=observer($root);$o->probe(true,AT+101);$r=$o->flush();
    check($r['status']==='persisted'&&$r['revision']===9,'later invocation recovers after contention');
    check($s->load()['last_effective_service_at']===AT+30,'later demand does not credit missed service');
} catch (Throwable $e) { fwrite(STDERR,$e->getMessage().PHP_EOL);$exit=1; }
finally { cleanup($root); }
echo PHP_EOL.'========== C3A SERVICE OBSERVER QA SUMMARY =========='.PHP_EOL;
echo 'Assertions passed: '.$passed.PHP_EOL.'RESULT: '.($exit===0?'PASS':'FAIL').PHP_EOL;
exit($exit);
