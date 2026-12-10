<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(403);exit(2);}
$repo=realpath($argv[1]??dirname(__DIR__,4));$leaseOnly=($argv[2]??null)==='--lease-only';
if ($repo===false||$argc>3||($argc===3&&!$leaseOnly)) exit(2);
require_once $repo.'/new/lib/sync_v3/lane_intent_lease.php';
use SyncV3\{LaneIntentLease as Lease,DynamicIntent,AdaptivePriorityPolicy,ServiceMemory,PriorityCoordinator};
const LOC='qa-d5b1';const NOW=2000000000;
$n=0;$rc=0;$roots=[];$owners=[];
function check(bool $ok,string $label):void {global $n;if(!$ok)throw new RuntimeException('FAIL: '.$label);++$n;echo "PASS | $label\n";}
function root():string {global $roots;$p=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sync-v3-d5b1-'.bin2hex(random_bytes(8));if(!mkdir($p,0700))throw new RuntimeException('fixture_root');$roots[]=$p;return $p;}
function clean(string $p):void {foreach(new FilesystemIterator($p,FilesystemIterator::SKIP_DOTS) as $f){if($f->isDir()&&!$f->isLink())clean($f->getPathname());else unlink($f->getPathname());}rmdir($p);}
function acquire(string $path) {$fp=fopen($path,'c+b');if($fp===false)throw new RuntimeException('fixture_open');$blocked=0;if(!flock($fp,LOCK_EX|LOCK_NB,$blocked)){fclose($fp);if($blocked===1)return null;throw new RuntimeException('fixture_lock');}return $fp;}
function available(string $path):bool {$fp=acquire($path);if($fp===null)return false;flock($fp,LOCK_UN);fclose($fp);return true;}
function obj(string $r,int $project=1,string $lane='terminal_historical'):DynamicIntent {return new DynamicIntent($r,LOC,$project,$lane);}
function decision(string $lane='terminal_historical',int $project=1,string $mode='productive',int $now=NOW):array {
    $s=ServiceMemory::initial(LOC,$project,$lane,$mode);
    for($at=$now-3000;$at<=$now;$at+=300)$s=ServiceMemory::observe($s,LOC,$project,$lane,$mode,$at,true);
    return (new AdaptivePriorityPolicy())->evaluate(LOC,$project,$lane,$mode,$now,true,$s);
}
function dynamic(string $r,array $d):?Lease {return Lease::tryDynamic($r,LOC,$d['project_id'],$d['lane'],$d,$d['as_of_epoch']);}
function status(DynamicIntent $o,string $mode='productive',int $now=NOW):string {return $o->inspect($mode,$now)['status'];}
function retain(?Lease $o):Lease {global $owners;if($o===null)throw new RuntimeException('missing_fixture_lease');$owners[]=$o;return $o;}
function adaptiveFiles(string $r):array {return glob($r.'/location-'.hash('sha256',LOC).'/adaptive-*')?:[];}
try {
    $r=root();$o=obj($r);mkdir(dirname($o->nominalPath()),0700);$path=$o->nominalPath();$d=decision();$calls=0;
    $take=function()use($path,&$calls){++$calls;return acquire($path);};
    $nominal=retain(Lease::tryNominal($take));
    check($calls===1,'nominal acquisition callback invoked once');
    check(!available($path),'nominal lease owns canonical lock');
    check(status($o)==='unpublished','nominal lease carries no adaptive metadata');
    check(adaptiveFiles($r)===[],'nominal branch creates no adaptive files');
    check(Lease::tryNominal($take)===null&&$calls===2,'nominal contention is nonblocking');
    check(dynamic($r,$d)===null,'dynamic cannot double-acquire nominal lease');
    check(!available($path),'failed dynamic attempt retains original ownership');
    $nominal->close();$nominal->close();check(available($path),'idempotent nominal close');
    check(status($o)==='inactive','nominal release visible');
    $a=retain(dynamic($r,$d));$m=$o->inspect('productive',NOW);$id=$m['metadata']['intent_id'];
    check($m['status']==='active'&&$m['metadata']['decision']===$d,'dynamic owns exact D1 generation');
    check($m['nominal_priority']===4&&$d['effective_priority']===2,'promotion preserves nominal identity');
    check(Lease::tryNominal($take)===null,'nominal cannot acquire dynamic-owned lock');
    check(dynamic($r,$d)===null,'duplicate dynamic publisher rejected');
    check($o->inspect('productive',NOW)['metadata']['intent_id']===$id,'contention does not replace active generation');
    check(status($o,'dry_run')==='other_mode','cross-mode owner visible without urgency');
    check(status($o,'productive',NOW+180)==='expired'&&!available($path),'expiry removes credit not exclusion');
    $a->close();$a->close();check(status($o)==='inactive'&&available($path),'dynamic close releases nominal and generation');
    check(!is_file($o->metadataPath())&&is_file($o->guardPath())&&is_file($path),'stable locks retained after close');
    $b=retain(dynamic($r,decision(now:NOW+1)));$new=$o->inspect('productive',NOW+1)['metadata']['intent_id'];
    check($new!==$id,'snapshot-style reacquisition mints fresh generation');
    $a->close();check($o->inspect('productive',NOW+1)['metadata']['intent_id']===$new,'old owner cannot close newer generation');$b->close();
    $fp=acquire($o->guardPath());$a=dynamic($r,$d);check($a===null,'guard contention yields without nominal acquisition');
    check(available($path),'guard contention leaves nominal free');flock($fp,LOCK_UN);fclose($fp);
    $a=retain(dynamic($r,$d));$fp=acquire($o->guardPath());$a->close();flock($fp,LOCK_UN);fclose($fp);
    check(status($o)==='inactive'&&is_file($o->metadataPath()),'contended close leaves only inactive orphan');
    $n1=retain(Lease::tryNominal($take));check(status($o)==='orphaned','nominal reacquisition cannot inherit old generation');$n1->close();
    $a=retain(dynamic($r,$d));check(status($o)==='active','new generation recovers orphan');$a->close();
    try{Lease::tryNominal(static function(){throw new RuntimeException('fixture_acquire_error');});throw new LogicException('expected exception');}catch(RuntimeException $e){check($e->getMessage()==='fixture_acquire_error','nominal errors propagate unchanged');}
    try{Lease::tryNominal(static fn()=>false);throw new RuntimeException('expected invalid handle');}catch(LogicException $e){check($e->getMessage()==='invalid_nominal_intent_lease','false is not contention');}
    try{dynamic($r,array_replace($d,['runnable'=>false]));throw new RuntimeException('expected invalid evidence');}catch(InvalidArgumentException $e){check($e->getMessage()==='dynamic_intent_invalid_decision','invalid readiness rejected');}
    check(available($path),'invalid decision leaves lock free');
    mkdir($o->metadataPath(),0700);try{dynamic($r,$d);throw new LogicException('expected storage error');}catch(RuntimeException $e){check($e->getMessage()==='dynamic_intent_storage_error','storage failure explicit');}rmdir($o->metadataPath());
    check(available($path),'failed publication releases nominal');
    $a=Lease::tryNominal($take);check($a!==null&&!available($path),'nominal destructor fixture');unset($a);check(available($path),'nominal destructor releases');
    $a=dynamic($r,$d);check($a!==null&&status($o)==='active','dynamic destructor fixture');unset($a);check(status($o)==='inactive'&&available($path),'dynamic destructor releases');
    foreach(ServiceMemory::LANES as $lane)foreach(ServiceMemory::MODES as $mode){$v=decision($lane,2,$mode);$a=retain(dynamic($r,$v));$x=obj($r,2,$lane);check($x->inspect($mode,NOW)['metadata']['decision']===$v&&!available($x->nominalPath()),'canonical ownership '.$lane.' '.$mode);$a->close();check(available($x->nominalPath()),'canonical release '.$lane.' '.$mode);}
    // Actual coordinator only: legacy acquisition and release through D5b.1.
    // No runtime opt-in or reflection bypass. No HTTP transport is constructed.
    if (!$leaseOnly) {
        require_once $repo.'/new/lib/sync_v3/priority_coordinator.php';
        $policy=(require $repo.'/new/lib/sync_v3/defaults.php')['coordination'];$policy['demand_aware_admission']=true;$policy['min_request_interval_ms']=0;
        $r=root();$coord=new PriorityCoordinator($r,LOC,1,'historical',$policy,static fn()=>NOW,static fn()=>1000000000);$x=obj($r,1,'stage_historical');
        try {
            check($coord->start(),'coordinator group starts');
            $block=retain(Lease::tryNominal(fn()=>acquire($x->nominalPath())));
            check($coord->enterLane('stage_historical')['decision']==='lock_busy','coordinator sees preexisting nominal owner');$block->close();
            check($coord->enterLane('stage_historical')['decision']==='admitted','coordinator retries same nominal lane');
            check(status($x)==='unpublished'&&!available($x->nominalPath()),'real coordinator owns canonical nominal lock');
            check(adaptiveFiles($r)===[],'real disabled coordinator produces no adaptive files');
            $budget=$coord->budget(17);check($budget->used()===0,'original lane budget untouched');
            $coord->suspendForSnapshot();check(available($x->nominalPath()),'snapshot suspension releases real nominal owner');
            check(available(dirname($x->nominalPath()).'/api.lock'),'snapshot suspension releases API first or alongside');
            check($coord->resumeSnapshot('stage_historical',static fn()=>false)['decision']==='day_changed','day guard prevents reacquisition');
            check(available($x->nominalPath()),'day guard leaves nominal free');
            $block=retain(Lease::tryNominal(fn()=>acquire($x->nominalPath())));
            check($coord->resumeSnapshot('stage_historical',static fn()=>true)['decision']==='lock_busy','snapshot resume respects competing owner');$block->close();
            check($coord->resumeSnapshot('stage_historical',static fn()=>true)['decision']==='admitted','snapshot resume reacquires real owner');
            check($coord->gate()['decision']==='ready'&&$coord->mayContinue(),'existing nominal gates preserved');
            check($budget->used()===0,'snapshot resume preserves original budget');
            $coord->leaveLane();$coord->leaveLane();check(available($x->nominalPath()),'real leaveLane is idempotent');
            check($coord->enterLane('terminal_historical')['decision']==='admitted','next nominal lane allowed');
            $z=obj($r);check(!available($z->nominalPath()),'next lane has separate owner');
            $coord->close();$coord->close();check(available($z->nominalPath()),'real close releases next owner');
            check(adaptiveFiles($r)===[],'whole disabled lifecycle creates no adaptive files');
        } finally {$coord->close();}
        // A D2 publisher can contend with a legacy coordinator but cannot grant
        // it urgency. This isolated fixture does not authorize mixed deployment.
        $r=root();$coord=new PriorityCoordinator($r,LOC,1,'historical',$policy,static fn()=>NOW,static fn()=>1000000000);
        try {
            check($coord->start(),'second group starts');$x=obj($r,1,'stage_historical');$a=retain(dynamic($r,decision('stage_historical')));
            check($coord->enterLane('stage_historical')['decision']==='lock_busy','real coordinator cannot double-lock D2 owner');
            check(status($x)==='active','failed coordinator acquisition preserves D2 publication');$a->close();
            check($coord->enterLane('stage_historical')['decision']==='admitted','real coordinator admits after D2 close');
            check(status($x)==='unpublished','legacy reacquisition does not inherit urgency');
        } finally {$coord->close();}
        check(available($x->nominalPath()),'real final cleanup releases owner');
    }
} catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);$rc=1;}
finally{foreach($owners as $a)$a->close();unset($a,$nominal,$b,$n1,$block);foreach($roots as $r)clean($r);}
$label=$leaseOnly?'D5B1 LEASE-ONLY':'D5B1 LANE INTENT LEASE';
echo "\n========== $label QA SUMMARY ==========\nAssertions passed: $n\nRESULT: ".($rc===0?'PASS':'FAIL').PHP_EOL;exit($rc);
