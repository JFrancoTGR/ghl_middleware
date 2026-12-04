<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(403);exit; }
require_once dirname(__DIR__,2).'/lib/sync_v3/priority_coordinator.php';
require_once dirname(__DIR__,2).'/lib/sync_v3/stage_sync.php';
require_once dirname(__DIR__,2).'/lib/sync_v3/terminal_sync.php';
use SyncV3\{PriorityCoordinator,ApiFailure,RequestBudget,HttpClient,GhlClient,IdentityIndex,IdentityResolver,StageEngine,TerminalEngine,RunMetrics,JsonlLogger};
function check(bool $ok,string $label):void { if (!$ok) throw new RuntimeException('FAIL '.$label);echo 'PASS '.$label.PHP_EOL; }
function failure(callable $fn,string $reason,?string $retry=null):void {
    try {$fn();}catch(ApiFailure $e){check($e->reason===$reason&&($retry===null||$e->retryAfter===$retry),$reason);return;}
    throw new RuntimeException('FAIL expected '.$reason);
}
function rejected(callable $fn,string $reason):void {
    try {$fn();}catch(LogicException $e){check($e->getMessage()===$reason,$reason);return;}
    throw new RuntimeException('FAIL expected '.$reason);
}
function cleanup(string $path):void { if (!is_dir($path)) {@unlink($path);return;}foreach(new FilesystemIterator($path) as $f)cleanup($f->getPathname());rmdir($path); }
function response(int $status,array $json=[],?string $retry=null):array {return ['status'=>$status,'body'=>json_encode($json,JSON_THROW_ON_ERROR),'errno'=>0,'retry_after'=>$retry];}
$policy=['window_limit'=>60,'window_seconds'=>60,'cooldown_fallback_seconds'=>60,'deadline_seconds'=>180];
// Child holds real OS locks; termination must release them without stale PID files.
if (($argv[1]??'')==='worker') {
    $c=new PriorityCoordinator($argv[2],'crash-loc',1,'daily',$policy,static function()use($argv){return (int)$argv[3];});
    if (!$c->start()||$c->enterLane('stage_daily')['decision']!=='admitted') exit(2);
    $c->budget(20)->reserve();echo "READY\n";fflush(STDOUT);fgets(STDIN);exit;
}
$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sync-v3-coord-'.bin2hex(random_bytes(8));mkdir($root,0700);
$wall=2000000000;$tick=1000000000;$all=[];$child=null;$pipes=[];
function coordinator(string $loc,int $project,string $group,array $over=[]):PriorityCoordinator {
    global $root,$policy,$wall,$tick,$all;
    $c=new PriorityCoordinator($root,$loc,$project,$group,array_replace($policy,$over),static function()use(&$wall){return $wall;},static function()use(&$tick){return $tick;});$all[]=$c;return $c;
}
function admit(PriorityCoordinator $c,string $lane):void { if (!$c->start()||$c->enterLane($lane)['decision']!=='admitted') throw new RuntimeException('FAIL admission '.$lane); }
function quotaPath(string $loc):string {global $root;return $root.DIRECTORY_SEPARATOR.'location-'.hash('sha256',$loc).DIRECTORY_SEPARATOR.'quota.json';}
$config=['project_id'=>1,'ghl_location_id'=>'engine-loc','ghl_pipeline_id'=>'pipe','ghl_stage_field_id'=>'cf','stage_map'=>[1=>'s1',2=>'s2'],'terminal_map'=>[4=>'won',5=>'lost',6=>'abandoned'],'owner_map'=>[63=>'A',65=>'B']];
try {
    $h=coordinator('main-loc',1,'historical');admit($h,'stage_historical');$b=$h->budget(17);$b->reserve();
    $duplicate=coordinator('main-loc',1,'historical');check(!$duplicate->start(),'duplicate process rejected');$duplicate->close();
    $other=coordinator('main-loc',2,'historical');check($other->start()&&$other->enterLane('stage_historical')['decision']==='lock_busy','same priority serialized across projects');$other->close();
    $d=coordinator('main-loc',2,'daily');check($d->start(),'daily announces intent before CAPISoft fetch');
    check($h->gate()['yield_to']===2&&!$h->mayContinue(),'historical sees daily group intent');
    $g=$d->enterLane('stage_daily');check($g['decision']==='lock_busy','daily waits for safe release');
    check($h->gate()['yield_to']===1,'P1 intent outranks P2 group');
    failure(static function()use($b){$b->reserve();},'priority_yield');check($b->used()===1,'yield does not reserve local or shared budget');
    $h->leaveLane();check($d->enterLane('stage_daily')['decision']==='admitted','higher priority acquires after cooperative release');
    $b1=$d->budget(20);$b1->reserve();rejected(static function()use($d){$d->budget(20);},'invalid_coordinated_budget');
    $d->leaveLane();failure(static function()use($b1){$b1->reserve();},'coordination_error');
    check($h->enterLane('terminal_historical')['yield_to']===2,'daily gap retains P2 preference');
    check($d->enterLane('terminal_daily')['decision']==='admitted','P2 starts after P1');$b2=$d->budget(20);$b2->reserve();
    failure(static function()use($b1){$b1->reserve();},'coordination_error');
    $d->close();check($h->enterLane('terminal_historical')['decision']==='admitted','P4 progresses after bounded daily group');
    $h->leaveLane();rejected(static function()use($h){$h->enterLane('stage_historical');},'invalid_lane_admission');$h->close();
    $x=coordinator('main-loc',3,'daily');$y=coordinator('isolated-loc',3,'daily');admit($x,'stage_daily');admit($y,'stage_daily');check($x->gate()['decision']==='ready'&&$y->gate()['decision']==='ready','different location isolated');$x->close();$y->close();
    // Hard shared quota survives lane/project changes; no actual transport on refusal.
    $a=coordinator('quota-loc',1,'daily',['window_limit'=>3]);admit($a,'stage_daily');$b=$a->budget(2);$b->reserve();$b->reserve();failure(static function()use($b){$b->reserve();},'budget_exhausted');$a->close();
    $a=coordinator('quota-loc',2,'historical',['window_limit'=>3]);admit($a,'stage_historical');$b=$a->budget(3);$b->reserve();failure(static function()use($b){$b->reserve();},'shared_budget_exhausted','61');check($b->used()===1,'shared quota exhaustion does not increment lane counter');$a->close();
    $a=coordinator('quota-loc',3,'daily',['window_limit'=>3]);check($a->start()&&$a->enterLane('stage_daily')['decision']==='shared_budget_exhausted','P1 cannot bypass shared ceiling');$wall+=60;check($a->enterLane('stage_daily')['retry_after']==='1','whole-second window conservative boundary');++$wall;check($a->enterLane('stage_daily')['decision']==='admitted','shared window replenishes');$a->close();
    $a=coordinator('quota-loc',3,'daily',['window_limit'=>4]);$a->start();failure(static function()use($a){$a->enterLane('stage_daily');},'coordination_error');$a->close();
    // Test actual GHL client reads AND writes with the guarded budget.
    $a=coordinator('cool-loc',1,'historical');admit($a,'stage_historical');$b=$a->budget(17);$calls=0;
    $cfg=array_replace($config,['ghl_location_id'=>'cool-loc']);
    $ghl=new GhlClient(new HttpClient(static function()use(&$calls){++$calls;return response(429,[],'75');}),$b,'mock','cool-loc','productive',$cfg);
    $r=$ghl->updateOpportunity('o1',['status'=>'won']);check($r['decision']==='rate_limited'&&$r['attempted']&&$r['retry_after']==='75'&&$calls===1,'actual 429 publishes shared cooldown');
    failure(static function()use($ghl){$ghl->getOpportunity('o1');},'cooldown_required');$a->close();
    $a=coordinator('cool-loc',2,'daily');check($a->start()&&$a->enterLane('stage_daily')['retry_after']==='75','429 shared across projects and modes');$wall+=74;check($a->enterLane('stage_daily')['retry_after']==='1','cooldown remains until expiry');++$wall;check($a->enterLane('stage_daily')['decision']==='admitted','cooldown expires at boundary');$a->close();
    foreach ([['date',gmdate('D, d M Y H:i:s',$wall+95).' GMT',95],['missing',null,60],['malformed','invalid',60],['zero','0',1]] as [$label,$retry,$seconds]) {
        $loc='retry-'.$label;$a=coordinator($loc,1,'daily');admit($a,'stage_daily');$b=$a->budget(20);$b->reserve();$b->markRateLimited($retry);$a->close();
        $a=coordinator($loc,2,'historical');check($a->start()&&$a->enterLane('stage_historical')['retry_after']===(string)$seconds,'Retry-After '.$label);$a->close();
    }
    $a=coordinator('read429-loc',1,'historical');admit($a,'stage_historical');$b=$a->budget(17);$d=coordinator('read429-loc',2,'daily');$calls=0;
    $cfg=array_replace($config,['ghl_location_id'=>'read429-loc']);
    $ghl=new GhlClient(new HttpClient(static function()use($d,&$calls){++$calls;$d->start();return response(429,[],'90');}),$b,'mock','read429-loc','dry_run',$cfg);
    failure(static function()use($ghl){$ghl->searchContacts('email','mock@example.invalid');},'rate_limit','90');$a->close();
    check($calls===1&&$d->enterLane('stage_daily')['retry_after']==='90','read 429 published despite higher priority arriving in flight');$d->close();
    $a=coordinator('write-quota-loc',1,'daily',['window_limit'=>1]);admit($a,'stage_daily');$b=$a->budget(1);$b->reserve();$a->close();
    $a=coordinator('write-quota-loc',2,'historical',['window_limit'=>1]);check($a->start()&&$a->enterLane('terminal_historical')['decision']==='shared_budget_exhausted','quota prevents admission before transport');$a->close();
    $a=coordinator('deadline-loc',1,'daily',['deadline_seconds'=>2]);admit($a,'stage_daily');$b=$a->budget(20);$b->reserve();$tick+=2000000000;failure(static function()use($b){$b->reserve();},'deadline');
    $b->markRateLimited('90');$a->close();$a=coordinator('deadline-loc',2,'historical',['deadline_seconds'=>2]);check($a->start()&&$a->enterLane('stage_historical')['retry_after']==='90','429 still published after deadline');$a->close();
    $a=coordinator('corrupt-loc',1,'daily');admit($a,'stage_daily');$b=$a->budget(20);$b->reserve();$a->close();file_put_contents(quotaPath('corrupt-loc'),'bad JSON');
    $a=coordinator('corrupt-loc',2,'daily');$a->start();failure(static function()use($a){$a->enterLane('stage_daily');},'coordination_error');check(file_get_contents(quotaPath('corrupt-loc'))==='bad JSON','corrupt quota is not reset');$a->close();
    $a=coordinator('clock-loc',1,'daily');admit($a,'stage_daily');$a->budget(20)->reserve();$a->close();--$wall;$a=coordinator('clock-loc',2,'daily');$a->start();failure(static function()use($a){$a->enterLane('stage_daily');},'coordination_error');$a->close();++$wall;
    // A higher priority can arrive between two identity reads, not just between PUTs.
    $a=coordinator('engine-loc',1,'historical');admit($a,'stage_historical');$b=$a->budget(17);$calls=0;$d=coordinator('engine-loc',2,'daily');
    $ghl=new GhlClient(new HttpClient(static function()use(&$calls,$d){++$calls;$d->start();return response(200,['contacts'=>[['id'=>'c1']]]);}),$b,'mock','engine-loc','productive',$config);
    $row=['id'=>1,'proyecto_id'=>1,'etapa_id'=>2,'etapa'=>'Seguimiento','responsable_id'=>63,'emails'=>'mock@example.invalid'];
    $resolver=new IdentityResolver($ghl,new IdentityIndex(1,[$row]),'pipe','engine-loc');$r=(new StageEngine($ghl,$resolver,$config))->reconcile($row);
    $m=new RunMetrics('productive',17);$m->recordStageResult($r);check($r['decision']==='pending'&&$r['reason']==='priority_yield'&&$calls===1&&$m->summary()['priority_yields']===1&&$m->summary()['lookup_errors']===0,'yield during identity stops next GET and records correct metric');
    $r=$ghl->updateOpportunity('o1',['status'=>'open']);check($r['decision']==='deferred'&&!$r['attempted']&&$r['reason']==='priority_yield'&&$calls===1,'priority blocks PUT before transport');$a->close();$d->close();
    // Worst-case allowed identity fanout plus all five Stage writes and verification.
    $defaults=require dirname(__DIR__,2).'/lib/sync_v3/defaults.php';
    foreach (['stage_historical','terminal_historical'] as $lane) {
        $loc='worst-'.$lane;$cfg=array_replace($config,['ghl_location_id'=>$loc]);$a=coordinator($loc,1,'historical');admit($a,$lane);$b=$a->budget($defaults['budgets'][$lane]);
        $contact=['id'=>'c1','locationId'=>$loc,'assignedTo'=>'B','customFields'=>[]];$opp=['id'=>'o1','contactId'=>'c1','locationId'=>$loc,'pipelineId'=>'pipe','pipelineStageId'=>'s1','status'=>'abandoned','assignedTo'=>'B'];$puts=0;
        $ghl=new GhlClient(new HttpClient(static function($method,$url,$headers,$body)use(&$contact,&$opp,&$puts){
            if ($method==='POST') return response(200,['contacts'=>[['id'=>'c1']]]);
            $isContact=strpos($url,'/contacts/')!==false;
            if ($method==='GET') return $isContact?response(200,['contact'=>$contact+['opportunities'=>[$opp]]]):response(200,['opportunity'=>$opp]);
            ++$puts;$p=json_decode($body,true,512,JSON_THROW_ON_ERROR);
            if ($isContact) {if(isset($p['customFields']))$contact['customFields']=[['id'=>'cf','value'=>$p['customFields'][0]['fieldValue']]];else $contact=array_replace($contact,$p);return response(200,['contact'=>$contact]);}
            $opp=array_replace($opp,$p);return response(200,['opportunity'=>$opp]);
        }),$b,'mock',$loc,'productive',$cfg);
        $row['emails']=implode(';',array_map(static function($i){return 'mock'.$i.'@example.invalid';},range(1,8)));$row['etapa_id']=$lane==='stage_historical'?2:4;
        $resolver=new IdentityResolver($ghl,new IdentityIndex(1,[$row]),'pipe',$loc);$engine=$lane==='stage_historical'?new StageEngine($ghl,$resolver,$cfg):new TerminalEngine($ghl,$resolver,$cfg);$r=$engine->reconcile($row);
        check($r['fully_synced']&&$b->used()===$defaults['budgets'][$lane]&&$puts===($lane==='stage_historical'?5:1),'full fanout fits '.$lane);$a->close();
    }
    // Shared limits also include real reads in dry_run, never simulated PUTs.
    $loc='dry-loc';$a=coordinator($loc,1,'daily');admit($a,'stage_daily');$b=$a->budget(20);$calls=0;$cfg=array_replace($config,['ghl_location_id'=>$loc]);
    $ghl=new GhlClient(new HttpClient(static function()use(&$calls){++$calls;return response(200,['opportunity'=>['id'=>'o1','pipelineId'=>'pipe']]);}),$b,'mock',$loc,'dry_run',$cfg);
    $ghl->getOpportunity('o1');$r=$ghl->updateOpportunity('o1',['status'=>'won']);$a->close();$s=json_decode(file_get_contents(quotaPath($loc)),true);
    check($calls===1&&$b->used()===1&&$r['decision']==='simulated'&&count($s['requests'])===1,'dry run shares read quota but no PUT');
    require_once dirname(__DIR__,2).'/lib/sync_v3/logger.php';
    $log=new JsonlLogger($root,1,'stage_historical','productive');$log->start();$log->error('coordination_error');$log->end(new RunMetrics('productive',17),'shared_budget_exhausted');
    $logFiles=glob($root.'/productive/project-1/stage_historical-*.jsonl');$lines=file($logFiles[0],FILE_IGNORE_NEW_LINES);$last=json_decode(end($lines),true);
    check($last['stop_reason']==='shared_budget_exhausted'&&$last['shared_budget_deferrals']===0,'coordination stop reasons accepted by structured logging');
    // Real independent process, then abrupt termination. No network.
    $child=proc_open([PHP_BINARY,__FILE__,'worker',$root,(string)$wall],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($child)) throw new RuntimeException('worker_start_failed');
    stream_set_timeout($pipes[1],10);if (trim((string)fgets($pipes[1]))!=='READY') throw new RuntimeException('worker_not_ready');
    $a=coordinator('crash-loc',1,'daily');check(!$a->start(),'independent process lock held');
    $other=coordinator('crash-loc',2,'historical');check($other->start()&&$other->enterLane('stage_historical')['decision']==='priority_yield','independent process priority visible');$other->close();
    proc_terminate($child);foreach($pipes as $pipe)fclose($pipe);$pipes=[];proc_close($child);$child=null;
    check($a->start()&&$a->enterLane('stage_daily')['decision']==='admitted','OS releases locks after process termination');$a->budget(20)->reserve();$a->close();
    check(count(json_decode(file_get_contents(quotaPath('crash-loc')),true)['requests'])===2,'reservation persisted and still counts despite process termination');
} finally {
    if(is_resource($child)){proc_terminate($child);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($child);}
    foreach($all as $c)$c->close();cleanup($root);
}
echo 'ALL COORDINATOR TESTS PASSED',PHP_EOL;
