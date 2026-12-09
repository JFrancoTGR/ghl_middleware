<?php
declare(strict_types=1);
// Local integration QA. No real HTTP transport, tokens or production storage.
if (PHP_SAPI!=='cli'||$argc!==2) exit(2);
$repo=realpath($argv[1]);if ($repo===false) exit(2);
require_once $repo.'/new/lib/sync_v3/sync_runner.php';
use SyncV3\{HttpClient,CapisoftClient,SyncRunner,CheckpointStore,ServiceMemoryStore,PriorityCoordinator,SnapshotHandoff};
$n=0;$roots=[];$locks=[];$rc=0;
function check(bool $ok,string $label):void {global $n;if(!$ok)throw new RuntimeException($label);++$n;echo "PASS | $label\n";}
function reply(int $http,array $body=[],int $errno=0,?string $retry=null):array {return ['status'=>$http,'body'=>json_encode($body,JSON_THROW_ON_ERROR),'errno'=>$errno,'retry_after'=>$retry];}
function root():string {global $roots;$p=sys_get_temp_dir().'/sync-v3-c3b-'.bin2hex(random_bytes(8));if(!mkdir($p,0700))throw new RuntimeException('fixture_root');$roots[]=$p;return $p;}
function rmTree(string $p):void {if(is_link($p)||!is_dir($p)){if(file_exists($p)||is_link($p))unlink($p);return;}foreach(new FilesystemIterator($p,FilesystemIterator::SKIP_DOTS) as $f)rmTree($f->getPathname());rmdir($p);}
function row(int $id,string $date='2026-12-04',int $stage=2):array {
    return ['id'=>$id,'clave'=>(string)$id,'prospecto_id'=>$id,'proyecto_id'=>1,'created_at'=>$date.' 10:00:00',
        'etapa_id'=>$stage,'etapa'=>$stage===2?'Seguimiento':($stage===4?'Vendido':'Asignado'),'responsable_id'=>63,
        'emails'=>'mock'.$id.'@example.invalid','telefonos'=>''];
}
// Same engine transport contract as the versioned test_sync_runner.php.
final class World {
    public array $rows=[],$contacts=[],$opps=[],$calls=[],$puts=[];
    public int $fetches=0,$capiStatus=200;public $fault=null,$onFetch=null;
    public DateTimeImmutable $now;
    public function __construct(array $rows){$this->rows=$rows;$this->now=new DateTimeImmutable('2026-12-04T12:00:00-06:00');foreach($rows as $r){$i=$r['id'];$this->contacts[$i]=['id'=>'c'.$i,'locationId'=>'loc','assignedTo'=>'A','customFields'=>[['id'=>'cf','value'=>'1|2|Seguimiento']]];$this->opps[$i]=['id'=>'o'.$i,'contactId'=>'c'.$i,'locationId'=>'loc','pipelineId'=>'pipe','pipelineStageId'=>'s2','assignedTo'=>'A','status'=>'open'];}}
    public function capi($method,$url,$headers,$body):array {++$this->fetches;parse_str((string)parse_url($url,PHP_URL_QUERY),$q);if($method!=='GET'||($q['proyecto_id']??null)!=='1'||($q['por_pagina']??null)!=='400'||!isset($q['pagina'])||$body!==null)throw new RuntimeException('unexpected_capisoft_request');$page=(int)$q['pagina'];if($this->onFetch!==null)($this->onFetch)($this);$n=count($this->rows);return reply($this->capiStatus,['error'=>false,'data'=>array_slice($this->rows,($page-1)*400,400),'paginacion'=>['pagina'=>$page,'por_pagina'=>400,'total'=>$n,'total_paginas'=>(int)ceil($n/400)]]);}
    public function ghl($method,$url,$headers,$body):array {
        $p=$body===null?null:json_decode($body,true,512,JSON_THROW_ON_ERROR);$this->calls[]=[$method,$url,$p];if($method==='PUT')$this->puts[]=[$url,$p];
        if($this->fault!==null&&($r=($this->fault)($this,$method,$url,$p))!==null)return $r;
        if($method==='POST'){preg_match('/^mock(\d+)@example\.invalid$/D',$p['filters'][0]['value'],$m);$id=(int)($m[1]??0);return reply(200,['contacts'=>isset($this->contacts[$id])?[['id'=>'c'.$id]]:[]]);}
        preg_match('~/([co])(\d+)$~D',$url,$m);$id=(int)($m[2]??0);$isContact=($m[1]??'')==='c';
        if($method==='GET')return $isContact?reply(200,['contact'=>$this->contacts[$id]+['opportunities'=>[$this->opps[$id]]]]):reply(200,['opportunity'=>$this->opps[$id]]);
        if($method!=='PUT')throw new RuntimeException('unexpected_ghl_request');
        if($isContact){if(isset($p['customFields']))$this->contacts[$id]['customFields']=[['id'=>'cf','value'=>$p['customFields'][0]['fieldValue']]];else $this->contacts[$id]=array_replace($this->contacts[$id],$p);return reply(200,['contact'=>$this->contacts[$id]]);}
        $this->opps[$id]=array_replace($this->opps[$id],$p);return reply(200,['opportunity'=>$this->opps[$id]]);
    }
}
function run(World $w,string $root,array $cfg,string $group='daily',string $mode='productive',?callable $clock=null):array {
    $runner=new SyncRunner($cfg,$root,new CapisoftClient(new HttpClient([$w,'capi']),'mock'),new HttpClient([$w,'ghl']),'mock',$clock??static fn()=>$w->now);return $runner->run($group,$mode);
}
function mem(string $root,string $lane,string $mode='productive'):ServiceMemoryStore{return new ServiceMemoryStore($root,'loc',1,$lane,$mode);}
function state(string $root,string $lane,string $mode='productive'):CheckpointStore{return new CheckpointStore($root.'/state',1,$lane,$mode);}
function report(array $out,string $lane):array{return $out['lanes'][$lane]['service_memory']??[];}
function assertReport(array $out,string $lane,string $status,int $n,int $persisted,array $counts):void {
    $m=report($out,$lane);ksort($counts,SORT_STRING);
    check(($m['status']??null)===$status,"$lane: $status");
    check(($m['observations_captured']??null)===$n&&($m['observations_persisted']??null)===$persisted,"$lane: captured/persisted $n/$persisted");
    check(($m['evidence_counts']??null)===$counts,"$lane: exact evidence counts");
}
function endLog(string $root,string $lane,string $mode='productive'):array {
    $ends=[];foreach(glob($root.'/logs/'.$mode.'/project-1/'.$lane.'-*.jsonl')?:[] as $file)foreach(file($file,FILE_IGNORE_NEW_LINES) as $line){$j=json_decode($line,true,512,JSON_THROW_ON_ERROR);if($j['event']==='RUN_END')$ends[]=$j;}
    if(count($ends)!==1)throw new RuntimeException('expected one RUN_END');return $ends[0];
}
function active(string $path):bool {clearstatcache(true,$path);if(!is_file($path))return false;$fp=fopen($path,'c+b');if($fp===false)throw new RuntimeException('qa lock open');try{$blocked=0;if(flock($fp,LOCK_EX|LOCK_NB,$blocked)){flock($fp,LOCK_UN);return false;}if($blocked!==1)throw new RuntimeException('qa lock failed');return true;}finally{fclose($fp);}}
try {
    umask(0077);
    $cfg=array_replace(require $repo.'/new/lib/sync_v3/defaults.php',['project_id'=>1,'ghl_location_id'=>'loc','ghl_pipeline_id'=>'pipe','ghl_stage_field_id'=>'cf','stage_map'=>[1=>'s1',2=>'s2'],'owner_map'=>[63=>'A',65=>'B'],'terminal_map'=>[4=>'won',5=>'lost',6=>'abandoned'],'runner'=>['admission_wait_ms'=>30,'retry_seconds'=>60,'review_retry_seconds'=>300]]);
    check(($cfg['coordination']['service_memory_enabled']??null)===false,'disabled by default');
    $m=new \SyncV3\RunMetrics('productive',20);
    try{$m->setServiceMemory(['raw'=>'forbidden']);throw new RuntimeException('arbitrary telemetry accepted');}catch(InvalidArgumentException $e){check($e->getMessage()==='invalid_service_memory_metrics','memory telemetry schema enforced');}
    $cfg['coordination']['min_request_interval_ms']=0;$cfg['coordination']['demand_aware_admission']=true;
    foreach ([1,null,'true'] as $badFlag){$bad=$cfg;$bad['coordination']['service_memory_enabled']=$badFlag;try{run(new World([]),root(),$bad);throw new RuntimeException('invalid flag accepted');}catch(InvalidArgumentException $e){check($e->getMessage()==='invalid_service_memory_policy','strict flag validation');}}
    $bad=$cfg;$bad['coordination']['service_memory_enabled']=true;$bad['coordination']['demand_aware_admission']=false;
    try{run(new World([]),root(),$bad);throw new RuntimeException('missing prerequisite accepted');}catch(InvalidArgumentException $e){check($e->getMessage()==='invalid_service_memory_policy','requires demand-aware admission');}
    // Paired feature off/on, stage and terminal engines with real verified writes.
    $r0=root();$r1=root();$rows=[row(1),row(2,'2026-12-04',4),row(3,'2026-12-03'),row(4,'2026-12-03',4)];
    $w0=new World($rows);$w1=new World($rows);$w0->opps[1]['pipelineStageId']=$w1->opps[1]['pipelineStageId']='s1';
    $off=run($w0,$r0,$cfg);$cfg['coordination']['service_memory_enabled']=true;
    $w1->fault=static function($w,$method,$url,$p)use($r1){
        // No memory JSON for a lane while that lane is using API.
        $id=$method==='POST'?($p['filters'][0]['value']==='mock1@example.invalid'?1:2):(int)substr($url,-1);
        $lane=$id===1?'stage_daily':'terminal_daily';
        if(is_file($r1.'/service-memory/location-'.hash('sha256','loc').'/productive/project-1/'.$lane.'.json'))throw new RuntimeException('memory persisted during API');
        if(!active($r1.'/coordination/location-'.hash('sha256','loc').'/api.lock'))throw new RuntimeException('unexpected free API lock during dispatch');
        return null;
    };
    $on=run($w1,$r1,$cfg);check($off['ok']&&$on['ok'],'feature off/on both complete');
    check($off['ghl_requests']===$on['ghl_requests']&&$off['capisoft_requests']===$on['capisoft_requests']&&$w0->calls===$w1->calls&&$w0->puts===$w1->puts,'identical HTTP sequence and cost');
    check(!is_dir($r0.'/service-memory')&&report($off,'stage_daily')===[]&&!isset(endLog($r0,'stage_daily')['service_memory']),'disabled leaves no storage or telemetry');
    foreach(['stage_daily','terminal_daily'] as $lane){assertReport($on,$lane,'persisted',2,2,['demand_runnable'=>1,'verified_changed'=>1]);$s=mem($r1,$lane)->load();check($s['revision']===2&&$s['demand_state']==='runnable'&&$s['last_effective_service_at']===$w1->now->getTimestamp(),"$lane: verified service persisted");check(state($r0,$lane)->load()===state($r1,$lane)->load(),"$lane: identical checkpoint");check(endLog($r1,$lane)['service_memory']===report($on,$lane),"$lane: RUN_END matches result");}
    check(!active($r1.'/coordination/location-'.hash('sha256','loc').'/api.lock'),'API released');
    $w1->fault=null;$hist=run($w1,$r1,$cfg,'historical');assertReport($hist,'stage_historical','persisted',2,2,['demand_runnable'=>1,'verified_aligned'=>1]);assertReport($hist,'terminal_historical','persisted',2,2,['demand_runnable'=>1,'verified_changed'=>1]);
    // Idle, simulation and conflicts never manufacture service.
    $r=root();$w=new World([row(1)]);$w->opps[1]['pipelineStageId']='s1';$a=run($w,$r,$cfg,'daily','dry_run');
    check($a['ok']&&!$w->puts,'dry run has no writes');assertReport($a,'stage_daily','persisted',1,1,['demand_runnable'=>1,'simulated'=>1]);assertReport($a,'terminal_daily','persisted',1,1,['demand_idle'=>1]);
    check(mem($r,'stage_daily','dry_run')->load()['last_effective_service_at']===null&&mem($r,'stage_daily')->load()['revision']===0,'simulation never credits productive or dry-run change');
    check(mem($r,'terminal_daily','dry_run')->load()['demand_state']==='idle'&&$a['lanes']['terminal_daily']['ghl_requests']===0,'idle probe without HTTP');
    $r=root();$w=new World([row(1),row(2)]);$w->rows[1]['emails']=$w->rows[0]['emails'];$a=run($w,$r,$cfg);
    check($a['ok']&&$a['ghl_requests']===0,'identity conflict needs no HTTP');assertReport($a,'stage_daily','persisted',1,1,['demand_runnable'=>1,'review_required'=>2]);check(mem($r,'stage_daily')->load()['last_effective_service_at']===null,'review not effective');
    // Best-effort storage failure, same operational outcome.
    foreach(['busy','corrupt'] as $kind){$r=root();$w=new World([row(1)]);$store=mem($r,'stage_daily');$path=$store->path();$fp=null;if($kind==='busy'){$fp=fopen($path.'.lock','c+b');if(!$fp||!flock($fp,LOCK_EX|LOCK_NB))throw new RuntimeException('fixture lock');$locks[]=$fp;}else file_put_contents($path,'{broken');
        $a=run($w,$r,$cfg);check($a['ok']&&$a['ghl_requests']===2&&$a['lanes']['stage_daily']['already_aligned']===1,"$kind: sync unaffected");assertReport($a,'stage_daily',$kind==='busy'?'lock_busy':'storage_error',2,0,['demand_runnable'=>1,'verified_aligned'=>1]);check($a['lanes']['stage_daily']['pending_records']===0&&isset($a['lanes']['terminal_daily']),"$kind: checkpoint and next lane unaffected");if($fp!==null){flock($fp,LOCK_UN);fclose($fp);array_pop($locks);check(!is_file($path),'busy leaves no state');}else check(file_get_contents($path)==='{broken','corruption not overwritten');}
    // Force an optimistic revision mismatch AFTER a real engine verifies the row.
    $r=root();$w=new World([row(1)]);$w->fault=static function($w,$method,$url)use($r){if($method==='GET'&&strpos($url,'/c1')!==false){$st=state($r,'stage_daily');$s=$st->load();$st->save($s,$s['revision']);}return null;};$a=run($w,$r,$cfg);
    check(!$a['ok']&&$a['stop_reason']==='storage_error','final checkpoint save failure stops sync');assertReport($a,'stage_daily','persisted',1,1,['demand_runnable'=>1]);check(mem($r,'stage_daily')->load()['last_effective_service_at']===null,'uncommitted engine result earns no credit');check(isset(state($r,'stage_daily')->load()['pending']['1:1']),'recovery marker survives');
    // Uncertain remote write, existing pending contract preserved.
    $r=root();$w=new World([row(1),row(2,'2026-12-04',4)]);$w->opps[1]['assignedTo']='B';$w->fault=static function($w,$method){if($method==='PUT'){$w->opps[1]['assignedTo']='A';return reply(0,[],28);}return null;};$a=run($w,$r,$cfg);
    check(!$a['ok']&&$a['stop_reason']==='write_error'&&!isset($a['lanes']['terminal_daily']),'uncertain write stops group');assertReport($a,'stage_daily','persisted',1,1,['demand_runnable'=>1,'verification_pending'=>1]);check(mem($r,'stage_daily')->load()['last_effective_service_at']===null,'uncertain write not credited');
    // Admission denied by a higher priority: demand still observed, no service.
    $r=root();mkdir($r.'/coordination',0700);$w=new World([row(1,'2026-12-03')]);$block=new PriorityCoordinator($r.'/coordination','loc',2,'daily',$cfg['coordination'],static fn()=>$w->now->getTimestamp());
    try{check($block->start()&&$block->enterLane('stage_daily')['decision']==='admitted','urgent blocker acquired');$a=run($w,$r,$cfg,'historical');check($a['stop_reason']==='priority_yield'&&$a['ghl_requests']===0,'priority unchanged');assertReport($a,'stage_historical','persisted',1,1,['demand_runnable'=>1]);check(mem($r,'stage_historical')->load()['last_effective_service_at']===null,'deferral not credited');}finally{$block->close();}
    // Mid-record preemption may leave a durable retry, never service credit.
    $r=root();$w=new World([row(1,'2026-12-03')]);$block=null;
    $w->fault=static function($w,$method)use($r,$cfg,&$block){if($method==='POST'&&$block===null){$block=new PriorityCoordinator($r.'/coordination','loc',2,'daily',$cfg['coordination'],static fn()=>$w->now->getTimestamp());if(!$block->start()||$block->enterLane('stage_daily')['decision']!=='lock_busy')throw new RuntimeException('urgent intent setup');}return null;};
    try{$a=run($w,$r,$cfg,'historical');check($a['stop_reason']==='priority_yield'&&$a['ghl_requests']===1,'mid-record yield remains a safety stop');assertReport($a,'stage_historical','persisted',1,1,['demand_runnable'=>1,'resource_deferred'=>1]);check(mem($r,'stage_historical')->load()['last_effective_service_at']===null&&isset(state($r,'stage_historical')->load()['pending']['1:1']),'mid-record retry retained without credit');}finally{if($block!==null)$block->close();}
    // CAPISoft failure before a readiness probe must not fabricate idle state.
    $r=root();$w=new World([row(1)]);$w->capiStatus=503;$a=run($w,$r,$cfg);check(!$a['ok']&&$a['stop_reason']==='capisoft_error'&&!is_dir($r.'/service-memory'),'source failure creates no demand observation');
    // Refresh with real Daily service during Historical suspension. Keep one
    // observer for P3, record the two probes and two verified rows only once.
    $r=root();$w=new World([row(6,'2026-12-03'),row(7,'2026-12-03'),row(8,'2026-12-03')]);$w->rows=[row(7,'2026-12-03'),row(8,'2026-12-03')];
    $fresh=[row(6,'2026-12-03'),row(8,'2026-12-03')];$waiter=null;$served=false;$daily=null;
    $refresh=$cfg;$refresh['coordination']['snapshot_handoff_enabled']=true;$refresh['coordination']['snapshot_refresh_wait_ms']=3000;$refresh['runner']['admission_wait_ms']=500;
    $w->onFetch=static function($w)use($fresh){if($w->fetches===2)$w->rows=$fresh;};
    $w->fault=static function($w,$method)use($r,&$waiter){if($method==='POST'&&$waiter===null){$waiter=new SnapshotHandoff($r,1,'daily');if(!$waiter->announceDailyWaiter())throw new RuntimeException('announce waiter');}return null;};
    $clock=static function()use($w,$r,$refresh,&$waiter,&$served,&$daily):DateTimeImmutable {if(!$served&&$waiter!==null&&$waiter->tryAcquire()){$waiter->close();$served=true;$d=new World([row(100)]);$daily=run($d,$r,$refresh);$w->now=$w->now->modify('+2 seconds');}return $w->now;};
    try{$a=run($w,$r,$refresh,'historical','productive',$clock);check($a['ok']&&$served&&($daily['ok']??false)&&$w->fetches===2&&$a['ghl_requests']===4,'snapshot refresh retains cost and actual Daily service');assertReport($a,'stage_historical','persisted',4,4,['demand_runnable'=>2,'verified_aligned'=>2]);check(mem($r,'stage_historical')->load()['revision']===4,'refresh single logical observer');check(endLog($r,'stage_historical')['service_memory']===report($a,'stage_historical'),'refresh single RUN_END');}finally{if($waiter!==null)$waiter->close();}
    echo "\n========== C3B RUNTIME INTEGRATION QA SUMMARY ==========\nAssertions passed: $n\nRESULT: PASS\n";
} catch(Throwable $e){fwrite(STDERR,"FAIL | ".$e->getMessage()."\nAssertions passed: $n\nRESULT: FAIL\n");$rc=1;}
finally{foreach($locks as $fp)if(is_resource($fp)){flock($fp,LOCK_UN);fclose($fp);}foreach(array_reverse($roots) as $r)if(is_dir($r))rmTree($r);}
exit($rc);
