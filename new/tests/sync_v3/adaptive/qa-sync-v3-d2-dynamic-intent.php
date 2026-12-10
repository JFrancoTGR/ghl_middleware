<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(403);exit;}
use SyncV3\{DynamicIntent,AdaptivePriorityPolicy,ServiceMemory};
$repo=$argv[1]??dirname(__DIR__,4);
require_once $repo.'/new/lib/sync_v3/dynamic_intent.php';
const LOC='qa-location';const NOW=2000000000;const LANE='terminal_historical';
$passed=0;$roots=[];$children=[];
function check(bool $ok,string $label):void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);++$passed;echo 'PASS '.$label.PHP_EOL;}
function reject(callable $f,string $label):void {try{$f();}catch(InvalidArgumentException $e){check(true,$label);return;}throw new RuntimeException('FAIL '.$label);}
function root():string {global $roots;$p=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sync-v3-d2-'.bin2hex(random_bytes(8));if(!mkdir($p,0700))throw new RuntimeException('fixture_root');$roots[]=$p;return $p;}
function cleanup(string $p):void {foreach(new FilesystemIterator($p,FilesystemIterator::SKIP_DOTS) as $f){if($f->isDir()&&!$f->isLink())cleanup($f->getPathname());else unlink($f->getPathname());}rmdir($p);}
function memory(string $lane=LANE,int $project=1,string $mode='productive',int $wait=3000,int $fresh=0):array {
    $s=ServiceMemory::initial(LOC,$project,$lane,$mode);$start=NOW-$wait;$end=NOW-$fresh;
    for($at=$start;$at<$end;$at+=300)$s=ServiceMemory::observe($s,LOC,$project,$lane,$mode,$at,true);
    return ServiceMemory::observe($s,LOC,$project,$lane,$mode,$end,true);
}
function decision(string $lane=LANE,int $project=1,string $mode='productive',int $wait=3000,int $fresh=0):array {
    return (new AdaptivePriorityPolicy())->evaluate(LOC,$project,$lane,$mode,NOW,true,memory($lane,$project,$mode,$wait,$fresh));
}
function obj(string $root,int $project=1,string $lane=LANE,string $loc=LOC):DynamicIntent {return new DynamicIntent($root,$loc,$project,$lane);}
function held(string $path){$fp=fopen($path,'c+b');if(!flock($fp,LOCK_EX|LOCK_NB))throw new RuntimeException('fixture_lock');return $fp;}
function unlock($fp):void {flock($fp,LOCK_UN);fclose($fp);}
function status(DynamicIntent $o,string $mode='productive',int $now=NOW):string{return $o->inspect($mode,$now)['status'];}
function startChild(string $root,string $mode='productive',int $project=1):int {
    global $repo,$children;
    $p=proc_open([PHP_BINARY,__FILE__,$repo,'--child',$root,$mode,(string)$project],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($p))throw new RuntimeException('fixture_proc');$key=count($children);while(isset($children[$key]))++$key;
    $children[$key]=[$p,$pipes];$line=fgets($pipes[1]);if(trim((string)$line)!=='READY')throw new RuntimeException('child_not_ready '.trim((string)$line));return $key;
}
function stopChild(int $key,bool $crash=false):int {global $children;[$p,$pipes]=$children[$key];
    if($crash)proc_terminate($p,9);else {fwrite($pipes[0],"stop\n");fflush($pipes[0]);}
    foreach($pipes as $fp)fclose($fp);$code=proc_close($p);unset($children[$key]);return $code;
}
if(($argv[2]??null)==='--child') {
    $o=obj($argv[3],(int)$argv[5]);
    if(!$o->tryPublish(decision(LANE,(int)$argv[5],$argv[4]),NOW))exit(3);
    echo "READY\n";fflush(STDOUT);fgets(STDIN);$o->close();exit(0);
}
$exit=0;
try {
    $r=root();$a=obj($r);$b=obj($r);$d=decision();
    check(status($a)==='inactive'&&iterator_count(new FilesystemIterator($r,FilesystemIterator::SKIP_DOTS))===0,'empty inspection is read-only');
    check(basename($a->nominalPath())==='intent-p4-project-1-lane.lock','canonical nominal lock');
    check(basename(dirname($a->nominalPath()))==='location-'.hash('sha256',LOC),'canonical location namespace');
    check($d['effective_priority']===2&&$a->tryPublish($d,NOW),'publish real D1 promoted projection');
    $m=$b->inspect('productive',NOW);$id=$m['metadata']['intent_id'];
    check($m['status']==='active'&&$m['nominal_active']===true&&$m['nominal_priority']===4,'active P4 remains nominal P4');
    check($m['metadata']['decision']===$d&&$m['metadata']['published_at']===NOW&&$m['metadata']['expires_at']===NOW+180,'exact immutable D1 envelope');
    check(preg_match('/^[a-f0-9]{32}$/D',$id)===1,'unique generation id');
    $lease=substr($a->metadataPath(),0,-5).'-'.$id.'.lease';
    check(is_file($lease)&&is_file($a->guardPath())&&is_file($a->nominalPath()),'all protocol resources present');
    $bytes=file_get_contents($a->metadataPath());$time=filemtime($a->metadataPath());
    check(status($b,'productive',NOW+179)==='active','before expiry');
    check(status($b,'productive',NOW+180)==='expired'&&$b->inspect('productive',NOW+180)['metadata']===null,'exact expiry no promotion');
    check(status($b,'productive',NOW-1)==='future_metadata','future publication rejected');
    check(status($b,'dry_run')==='other_mode'&&$b->inspect('dry_run',NOW)['nominal_active']===true&&$b->inspect('dry_run',NOW)['metadata']===null,'shared lock no cross-mode credit');
    check(status(obj($r,2))==='inactive'&&status(obj($r,1,'stage_historical'))==='inactive'&&status(obj($r,1,LANE,'other-location'))==='inactive','project lane location isolation');
    check(!$b->tryPublish($d,NOW),'duplicate publisher cannot acquire nominal');
    check(file_get_contents($a->metadataPath())===$bytes&&filemtime($a->metadataPath())===$time,'inspection and contention preserve publication');
    try{$a->tryPublish($d,NOW);throw new RuntimeException('missing lifecycle rejection');}catch(LogicException $e){check($e->getMessage()==='dynamic_intent_already_active','one active generation per publisher');}
    $guard=held($a->guardPath());$g=$b->inspect('productive',NOW);
    check($g['status']==='guard_busy'&&$g['nominal_active']===null&&$g['metadata']===null,'guard contention is unknown not idle');
    check(!$b->tryPublish($d,NOW),'guard contention publication nonblocking');unlock($guard);
    // A corrupt or inconsistent envelope does not hide live nominal contention.
    foreach(['{bad',str_repeat('x',16385),json_encode(array_replace($m['metadata'],['expires_at'=>NOW+999])),json_encode(array_replace($m['metadata'],['decision'=>array_replace($d,['effective_priority'=>1])])),json_encode(array_replace($m['metadata'],['decision'=>array_replace($d,['mode'=>'bad'])]))] as $i=>$bad){
        file_put_contents($a->metadataPath(),$bad);$x=$b->inspect('productive',NOW);
        check($x['status']==='invalid_metadata'&&$x['nominal_active']===true&&$x['metadata']===null,'bad publication '.$i);
    }
    file_put_contents($a->metadataPath(),$bytes);check(status($b)==='active','valid publication restored');
    $a->close();$a->close();check(status($b)==='inactive'&&!file_exists($a->metadataPath())&&!file_exists($lease),'normal release removes generation');
    check(is_file($a->nominalPath())&&is_file($a->guardPath()),'stable locks never removed');
    check($b->tryPublish($d,NOW)&&$b->inspect('productive',NOW)['metadata']['intent_id']!==$id,'next generation never reuses token');$b->close();
    // Validate actual D1 outcomes across all lanes/modes and threshold boundaries.
    foreach(ServiceMemory::LANES as $i=>$lane)foreach(ServiceMemory::MODES as $mode)foreach([0,1,300,900,1200,2400,4800] as $wait){
        $x=obj($r,1,$lane);$v=decision($lane,1,$mode,$wait);
        check($x->tryPublish($v,NOW),'publish '.$lane.' '.$mode.' '.$wait);
        $read=$x->inspect($mode,NOW);check($read['status']==='active'&&$read['metadata']['decision']===$v&&$read['nominal_priority']===$i+1,'roundtrip '.$lane.' '.$mode.' '.$wait);$x->close();
    }
    foreach([899,900,901] as $fresh){$x=obj($r);$v=decision(LANE,1,'productive',3000,$fresh);
        check($x->tryPublish($v,NOW),'freshness publish '.$fresh);
        $expiry=$fresh<=900?NOW+901-$fresh:NOW+180;
        check($x->inspect('productive',NOW)['metadata']['expires_at']===$expiry&&status($x,'productive',$expiry)==='expired','freshness expiry '.$fresh);$x->close();}
    $policy=new AdaptivePriorityPolicy();$s=memory();
    $idle=ServiceMemory::observe($s,LOC,1,LANE,'productive',NOW,false);
    $served=ServiceMemory::observe($s,LOC,1,LANE,'productive',NOW,null,true);
    $badMemory=array_replace($s,['project_id'=>9]);
    foreach([[null,null],[ServiceMemory::initial(LOC,1,LANE,'productive'),null],[$idle,null],[$served,null],[$s,true],[$badMemory,null],[array_replace($s,['last_observed_at'=>NOW+1]),null]] as [$state,$review]) {
        $v=$policy->evaluate(LOC,1,LANE,'productive',NOW,true,$state,$review);$x=obj($r);
        check($v['promotion_level']===0&&$x->tryPublish($v,NOW),'nominal fallback '.$v['reason']);
        check($x->inspect('productive',NOW)['metadata']['decision']===$v,'nominal fallback roundtrip '.$v['reason']);$x->close();
    }
    foreach([['runnable'=>false],['runnable'=>null],['project_id'=>2],['lane'=>'stage_historical'],['location_hash'=>hash('sha256','other')],['mode'=>'bad'],['as_of_epoch'=>NOW-1],['nominal_priority'=>3],['effective_priority'=>1],['urgency_milli'=>4001],['urgency_milli'=>2499],['promotion_level'=>1],['reason'=>'aged'],['reason'=>'below_threshold'],['review_only'=>true],['demand_status'=>'idle'],['memory_revision'=>0],['demand_freshness_seconds'=>901],['unserved_demand_seconds'=>1],['threshold_seconds'=>0],['extra'=>'not allowed']] as $change){
        reject(fn()=>$a->tryPublish(array_replace($d,$change),NOW),'reject '.array_key_first($change));
    }
    $missing=$d;unset($missing['reason']);reject(fn()=>$a->tryPublish($missing,NOW),'reject missing field');
    reject(fn()=>$a->inspect('bad',NOW),'invalid read mode');reject(fn()=>$a->inspect('productive',0),'invalid read clock');
    reject(fn()=>obj($r,0),'invalid project');reject(fn()=>obj($r,1,'bad'),'invalid lane');reject(fn()=>obj($r,1,LANE,'../bad'),'invalid location');
    check(status($a)==='inactive','invalid publish has no ownership');
    // A legacy lock owner has no generation credit, even after a crash.
    $legacy=held($a->nominalPath());check(status($b)==='unpublished'&&!$b->tryPublish($d,NOW),'legacy nominal owner stays visible');unlock($legacy);
    $key=startChild($r);$read=$b->inspect('productive',NOW);$old=$read['metadata']['intent_id'];
    check($read['status']==='active'&&$read['metadata']['decision']===$d,'independent PHP process publication');
    check(!$b->tryPublish($d,NOW),'independent duplicate contention');
    $key2=startChild($r,'dry_run',2);$other=obj($r,2);
    check(status($other,'dry_run')==='active'&&status($other,'productive')==='other_mode'&&status($b)==='active','independent project mixed mode isolated');
    check(stopChild($key2)===0&&status($other,'dry_run')==='inactive','independent normal close');
    stopChild($key,true);check(status($b)==='inactive','abrupt process termination releases ownership');
    check(is_file($b->metadataPath()),'crash leaves old publication on disk');
    $legacy=held($b->nominalPath());$x=$b->inspect('productive',NOW);
    check($x['status']==='orphaned'&&$x['nominal_active']===true&&$x['metadata']===null,'legacy reacquisition cannot inherit crashed generation');unlock($legacy);
    check($b->tryPublish($d,NOW)&&$b->inspect('productive',NOW)['metadata']['intent_id']!==$old,'recovery new generation');
    check(!file_exists(substr($b->metadataPath(),0,-5).'-'.$old.'.lease'),'inactive generation swept');$b->close();
    // Close while another reader owns guard: release resources, leave harmless orphan.
    check($a->tryPublish($d,NOW),'publish before contended close');$guard=held($a->guardPath());$a->close();unlock($guard);
    check(status($b)==='inactive'&&is_file($b->metadataPath()),'contended close releases without blocking');
    $legacy=held($b->nominalPath());check(status($b)==='orphaned','contended close never leaks urgency to legacy owner');unlock($legacy);
    check($b->tryPublish($d,NOW),'recover after contended close');$b->close();
    // Failure before atomic rename must release both ownership resources.
    mkdir($a->metadataPath(),0700);try{$a->tryPublish($d,NOW);throw new LogicException('expected storage error');}catch(RuntimeException $e){check($e->getMessage()==='dynamic_intent_storage_error','publication failure explicit');}
    rmdir($a->metadataPath());check(status($b)==='inactive'&&$b->tryPublish($d,NOW),'failed publication releases nominal and lease');$b->close();
    if(DIRECTORY_SEPARATOR!=='\\'){
        symlink($a->nominalPath(),$a->metadataPath());$legacy=held($a->nominalPath());check(status($b)==='storage_error','symlink metadata rejected');unlock($legacy);unlink($a->metadataPath());
    } else {check(true,'symlink fixture skipped on Windows (privilege dependent)');}
} catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);$exit=1;}
finally{foreach(array_keys($children) as $key)stopChild($key,true);foreach(['a','b','x','other'] as $name)if(isset($$name)&&$$name instanceof DynamicIntent)$$name->close();foreach($roots as $r)cleanup($r);}
echo "\n========== D2 DYNAMIC INTENT QA SUMMARY ==========\nAssertions passed: $passed\nRESULT: ".($exit===0?'PASS':'FAIL').PHP_EOL;exit($exit);
