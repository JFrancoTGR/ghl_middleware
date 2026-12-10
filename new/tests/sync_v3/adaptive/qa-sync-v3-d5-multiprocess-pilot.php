<?php
declare(strict_types=1);
// Six actual coordinators, real filesystem locks, synthetic reservations only.
if(PHP_SAPI!=='cli')exit(2);
$worker=($argv[1]??null)==='--worker';$repo=realpath($argv[$worker?2:1]??'');if($repo===false)exit(2);
require_once $repo.'/new/lib/sync_v3/priority_coordinator.php';
use SyncV3\{AdaptiveRuntimeSession,PriorityCoordinator,ServiceObserver,ServiceMemoryStore,DynamicIntent};
const LOC='qa-d5-multiprocess';const NOW=2000000000;const PROJECTS=[1,2,5,12,13,19];
function policy():array{return array_replace((require $GLOBALS['repo'].'/new/lib/sync_v3/defaults.php')['coordination'],['adaptive_priority_enabled'=>true,'demand_aware_admission'=>true,'service_memory_enabled'=>true,'min_request_interval_ms'=>0]);}
function coordRoot(string $r):string{return $r.'/coordination';}
function locationDir(string $r):string{return coordRoot($r).'/location-'.hash('sha256',LOC);}
function check(bool $ok,string $label):void{global $n;if(!$ok)throw new RuntimeException($label);++$n;echo "PASS | $label\n";}
function cleanup(string $p):void{foreach(new FilesystemIterator($p,FilesystemIterator::SKIP_DOTS) as $f){if($f->isDir()&&!$f->isLink())cleanup($f->getPathname());else unlink($f->getPathname());}rmdir($p);}
if($worker){
    $r=$argv[3];$id=(int)$argv[4];$lane=$argv[5];$session=new AdaptiveRuntimeSession(coordRoot($r),LOC,$id,'productive',policy(),PROJECTS);
    $o=new ServiceObserver($r,LOC,$id,$lane,'productive');$c=new PriorityCoordinator(coordRoot($r),LOC,$id,str_ends_with($lane,'daily')?'daily':'historical',policy(),static fn()=>NOW,adaptive:$session);
    $rc=0;try{
        if(!$c->start())throw new RuntimeException('group_busy');$c->bindAdaptiveLane($lane,$o,static function(int $t)use($o):bool{$o->probe(true,$t);return true;});
        if($c->enterLane($lane)['decision']!=='lock_busy')throw new RuntimeException('barrier_failed');
        file_put_contents($r.'/ready-'.$id,'1');$end=hrtime(true)+15000000000;
        do{$g=$c->enterLane($lane);if($g['decision']==='admitted')break;if(!in_array($g['decision'],['lock_busy','priority_yield'],true))throw new RuntimeException('unexpected_gate_'.$g['decision']);usleep(20000);}while(hrtime(true)<$end);
        if($g['decision']!=='admitted')throw new RuntimeException('admission_timeout');
        $b=$c->budget(12);$b->reserve();$fp=fopen($r.'/dispatch.lock','c+b');if($fp===false||!flock($fp,LOCK_EX|LOCK_NB))throw new RuntimeException('overlapping_dispatch');
        try{file_put_contents($r.'/dispatch.jsonl',json_encode(['project'=>$id,'lane'=>$lane,'reserved'=>$b->used()],JSON_THROW_ON_ERROR)."\n",FILE_APPEND);usleep(10000);}finally{flock($fp,LOCK_UN);fclose($fp);}
        $c->leaveLane();$o->flush();echo "WORKER_PASS $id\n";
    }catch(Throwable $e){fwrite(STDERR,$e->getMessage()."\n");$rc=1;}finally{$c->close();}exit($rc);
}
$n=0;$rc=0;$children=[];$api=null;$r=sys_get_temp_dir().'/sync-v3-d5-mp-'.bin2hex(random_bytes(8));
try{
    umask(0077);if(!mkdir($r,0700)||!mkdir(coordRoot($r),0700))throw new RuntimeException('fixture_root');
    $s=new AdaptiveRuntimeSession(coordRoot($r),LOC,1,'productive',policy(),PROJECTS);$s->provision();
    $lanes=[1=>'stage_daily',2=>'terminal_daily',5=>'stage_historical',12=>'terminal_historical',13=>'stage_historical',19=>'terminal_historical'];
    foreach($lanes as $id=>$lane)if(str_ends_with($lane,'historical')){$m=new ServiceMemoryStore($r,LOC,$id,$lane,'productive');for($t=NOW-3600;$t<=NOW-300;$t+=300)$m->observe($t,true);}
    $api=fopen(locationDir($r).'/api.lock','c+b');if(!$api||!flock($api,LOCK_EX|LOCK_NB))throw new RuntimeException('barrier_lock');
    foreach($lanes as $id=>$lane){$p=proc_open([PHP_BINARY,__FILE__,'--worker',$repo,$r,(string)$id,$lane],[0=>['pipe','r'],1=>['file',$r.'/out-'.$id,'w'],2=>['file',$r.'/err-'.$id,'w']],$pipes);if(!is_resource($p))throw new RuntimeException('worker_launch');fclose($pipes[0]);$children[$id]=$p;}
    $end=hrtime(true)+10000000000;do{$ready=glob($r.'/ready-*')?:[];if(count($ready)===6)break;usleep(20000);}while(hrtime(true)<$end);
    check(count($ready)===6,'all six processes publish while API is held');
    foreach($lanes as $id=>$lane){$x=new DynamicIntent(coordRoot($r),LOC,$id,$lane);check($x->inspect('productive',NOW)['status']==='active','live published scope '.$id);}
    $state=static fn()=>json_decode(file_get_contents(locationDir($r).'/adaptive-service-ledger.json'),true,32,JSON_THROW_ON_ERROR);
    check($state()['grant']===null&&!file_exists(locationDir($r).'/quota.json'),'waiting processes have no grant or quota reservation');
    flock($api,LOCK_UN);fclose($api);$api=null;
    foreach($children as $id=>$p){$exit=proc_close($p);unset($children[$id]);check($exit===0&&str_contains(file_get_contents($r.'/out-'.$id),'WORKER_PASS '.$id),'worker completed '.$id.' '.trim(file_get_contents($r.'/err-'.$id)));}
    $rows=array_map(static fn($line)=>json_decode($line,true,16,JSON_THROW_ON_ERROR),file($r.'/dispatch.jsonl',FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES));
    check(count($rows)===6&&count(array_unique(array_column($rows,'project')))===6,'each project served exactly once');
    check($rows[0]['project']===1,'absolute P1 first');
    $p2=array_search(2,array_column($rows,'project'),true);check($p2>=2&&$p2<=3,'P2 protected after at most two promoted grants');
    check($state()['grant']===null,'no grant left after workers');
    $quota=json_decode(file_get_contents(locationDir($r).'/quota.json'),true,32,JSON_THROW_ON_ERROR);check(count($quota['requests'])===6,'quota exactly matches simulated dispatches');
    foreach($lanes as $id=>$lane){$x=new DynamicIntent(coordRoot($r),LOC,$id,$lane);check($x->inspect('productive',NOW)['status']==='inactive','released scope '.$id);}
    echo "\n========== D5 MULTIPROCESS PILOT QA SUMMARY ==========\nAssertions passed: $n\nRESULT: PASS\n";
}catch(Throwable $e){fwrite(STDERR,"FAIL | ".$e->getMessage()."\n");$rc=1;}finally{if(is_resource($api)){flock($api,LOCK_UN);fclose($api);}foreach($children as $p){proc_terminate($p);proc_close($p);}if(is_dir($r))cleanup($r);}exit($rc);
