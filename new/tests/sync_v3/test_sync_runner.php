<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(403);exit; }
require_once dirname(__DIR__,2).'/lib/sync_v3/sync_runner.php';
use SyncV3\{HttpClient,CapisoftClient,SyncRunner,CheckpointStore,Checkpoint,PriorityCoordinator,PendingHandoff,LaneRunner,RunMetrics,JsonlLogger,RequestBudget};
function check(bool $ok,string $label):void { if (!$ok) throw new RuntimeException('FAIL '.$label);echo 'PASS '.$label.PHP_EOL; }
function reply(int $http,array $body=[],int $errno=0,?string $retry=null):array {return ['status'=>$http,'body'=>json_encode($body,JSON_THROW_ON_ERROR),'errno'=>$errno,'retry_after'=>$retry];}
$roots=[];
function root():string {global $roots;$p=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sync-v3-runner-'.bin2hex(random_bytes(8));if (!mkdir($p,0700)) throw new RuntimeException('fixture_root');$roots[]=$p;return $p;}
register_shutdown_function(static function()use(&$roots){foreach($roots as $r){$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $f){if($f->isDir())rmdir($f->getPathname());else unlink($f->getPathname());}rmdir($r);}});
$config=array_replace(require dirname(__DIR__,2).'/lib/sync_v3/defaults.php',[
    'project_id'=>1,'ghl_location_id'=>'loc','ghl_pipeline_id'=>'pipe','ghl_stage_field_id'=>'cf',
    'stage_map'=>[1=>'s1',2=>'s2'],'owner_map'=>[63=>'A',65=>'B'],'terminal_map'=>[4=>'won',5=>'lost',6=>'abandoned'],
    'runner'=>['admission_wait_ms'=>30,'retry_seconds'=>60,'review_retry_seconds'=>300],
]);
function row(int $id,string $date='2026-12-04',int $stage=2):array {
    return ['id'=>$id,'clave'=>(string)$id,'prospecto_id'=>$id,'proyecto_id'=>1,'created_at'=>$date.' 10:00:00',
        'etapa_id'=>$stage,'etapa'=>$stage===2?'Seguimiento':($stage===4?'Vendido':'Asignado'),'responsable_id'=>63,
        'emails'=>'mock'.$id.'@example.invalid','telefonos'=>''];
}
final class MockWorld {
    public array $rows=[];public array $contacts=[];public array $opps=[];public array $calls=[];public array $puts=[];
    public int $fetches=0;public int $capiStatus=200;public $fault=null;public $onFetch=null;
    public DateTimeImmutable $now;
    public function __construct(array $rows){$this->rows=$rows;$this->now=new DateTimeImmutable('2026-12-04T12:00:00-06:00');foreach($rows as $r){$i=$r['id'];$this->contacts[$i]=['id'=>'c'.$i,'locationId'=>'loc','assignedTo'=>'A','customFields'=>[['id'=>'cf','value'=>'1|2|Seguimiento']]];$this->opps[$i]=['id'=>'o'.$i,'contactId'=>'c'.$i,'locationId'=>'loc','pipelineId'=>'pipe','pipelineStageId'=>'s2','assignedTo'=>'A','status'=>'open'];}}
    public function capi($method,$url,$headers,$body):array {++$this->fetches;parse_str((string)parse_url($url,PHP_URL_QUERY),$q);if($method!=='GET'||($q['proyecto_id']??null)!=='1'||($q['por_pagina']??null)!=='400'||!isset($q['pagina'])||$body!==null)throw new RuntimeException('unexpected_capisoft_request');$page=(int)$q['pagina'];if($this->onFetch!==null)($this->onFetch)($this);$n=count($this->rows);return reply($this->capiStatus,['error'=>false,'data'=>array_slice($this->rows,($page-1)*400,400),'paginacion'=>['pagina'=>$page,'por_pagina'=>400,'total'=>$n,'total_paginas'=>(int)ceil($n/400)]]);}
    public function ghl($method,$url,$headers,$body):array {
        $p=$body===null?null:json_decode($body,true,512,JSON_THROW_ON_ERROR);$this->calls[]=[$method,$url,$p];
        if($method==='PUT')$this->puts[]=[$url,$p];
        if($this->fault!==null&&($r=($this->fault)($this,$method,$url,$p))!==null)return $r;
        if($method==='POST') {preg_match('/^mock(\d+)@example\.invalid$/D',$p['filters'][0]['value'],$m);$id=(int)($m[1]??0);return reply(200,['contacts'=>isset($this->contacts[$id])?[['id'=>'c'.$id]]:[]]);}
        preg_match('~/([co])(\d+)$~D',$url,$m);$id=(int)($m[2]??0);$isContact=($m[1]??'')==='c';
        if($method==='GET')return $isContact?reply(200,['contact'=>$this->contacts[$id]+['opportunities'=>[$this->opps[$id]]]]):reply(200,['opportunity'=>$this->opps[$id]]);
        if($isContact){if(isset($p['customFields']))$this->contacts[$id]['customFields']=[['id'=>'cf','value'=>$p['customFields'][0]['fieldValue']]];else $this->contacts[$id]=array_replace($this->contacts[$id],$p);return reply(200,['contact'=>$this->contacts[$id]]);}
        $this->opps[$id]=array_replace($this->opps[$id],$p);return reply(200,['opportunity'=>$this->opps[$id]]);
    }
}
function run(MockWorld $w,string $root,string $group='daily',string $mode='productive',array $override=[]):array {global $config;$runner=new SyncRunner(array_replace($config,$override),$root,new CapisoftClient(new HttpClient([$w,'capi']),'mock'),new HttpClient([$w,'ghl']),'mock',static function()use($w){return $w->now;});return $runner->run($group,$mode);}
function state(string $root,string $lane,string $mode='productive'):CheckpointStore {if(!is_dir($root.'/state'))mkdir($root.'/state',0700);return new CheckpointStore($root.'/state',1,$lane,$mode);}
function seed(string $root,string $lane,int $id,int $retryAt=0):void {$store=state($root,$lane);$s=$store->load();$s=Checkpoint::beginDay($s,'2026-12-04');$s=Checkpoint::defer($s,$id,'pending',$retryAt);$store->save($s,$s['revision']);}
function hasPending(string $root,string $lane,int $id,string $mode='productive'):bool {return isset(state($root,$lane,$mode)->load()['pending']['1:'.$id]);}

// Real runners and engines, but only fake API transports and temporary private roots.
$r=root();$w=new MockWorld([row(1),row(2,'2026-12-04',4),row(3,'2026-12-03'),row(4,'2026-12-03',4)]);
$w->opps[1]['pipelineStageId']='s1';$w->opps[3]['assignedTo']='B';
$a=run($w,$r);check($a['ok']&&$a['capisoft_fetches']===1&&$w->fetches===1&&array_keys($a['lanes'])===['stage_daily','terminal_daily'],'daily one fetch P1 then P2');
check($a['lanes']['stage_daily']['changes_applied']===1&&$a['lanes']['terminal_daily']['changes_applied']===1&&$a['ghl_requests']===11,'daily independent lanes and exact request total');
check($a['lanes']['stage_daily']['capisoft_fetch_id']===$a['lanes']['terminal_daily']['capisoft_fetch_id'],'same fetch id in both lanes');
check($w->opps[1]['pipelineStageId']==='s2'&&$w->opps[2]['status']==='won'&&$w->opps[3]['assignedTo']==='B'&&$w->opps[4]['status']==='open','daily only changes today');
$b=run($w,$r,'historical');check($b['ok']&&$w->fetches===2&&array_keys($b['lanes'])===['stage_historical','terminal_historical'],'historical one fetch P3 then P4');
check($w->opps[3]['assignedTo']==='A'&&$w->opps[4]['status']==='won'&&$b['ghl_requests']===11,'historical both motors integrated');
$w->puts=[];$a=run($w,$r);check(!$w->puts&&$a['ghl_requests']===4&&$a['lanes']['stage_daily']['already_aligned']===1&&$a['lanes']['terminal_daily']['already_aligned']===1,'next daily pass reads without redundant PUT');
check(state($r,'stage_daily')->load()['cycle']===2&&state($r,'stage_historical')->load()['cycle']===1,'independent repeated cycles');
$logs=glob($r.'/logs/productive/project-1/*.jsonl');check(count($logs)===4,'all lane logs independent');
foreach($logs as $file){$raw=file_get_contents($file);if(strpos($raw,'example.invalid')!==false||strpos($raw,'mock-token')!==false)throw new RuntimeException('PII leaked');}
check(true,'logs contain no source emails or tokens');

$r=root();$w=new MockWorld([row(1),row(2,'2026-12-04',4)]);$w->opps[1]['pipelineStageId']='s1';
$a=run($w,$r,'daily','dry_run');check($a['ok']&&!$w->puts&&$a['ghl_requests']===6&&$a['lanes']['stage_daily']['dry_run_planned']===1&&$a['lanes']['terminal_daily']['dry_run_planned']===1,'dry run entire group no PUT');
check(state($r,'stage_daily')->load()['revision']===0&&state($r,'stage_daily','dry_run')->load()['cycle']===1,'dry run state isolated');

// Budget exhaustion after journaled attempt, then resume fresh with no starvation.
$r=root();$rows=[];for($i=1;$i<=15;++$i)$rows[]=row($i);$w=new MockWorld($rows);
$a=run($w,$r);$s=state($r,'stage_daily')->load();check($a['lanes']['stage_daily']['stop_reason']==='budget_exhausted'&&$a['lanes']['stage_daily']['records_processed']===10&&$s['cursor']['id']===6,'daily budget persists keyset cursor');
$b=run($w,$r);check($b['lanes']['stage_daily']['records_processed']===5&&$b['lanes']['stage_daily']['cycles_completed']===1&&state($r,'stage_daily')->load()['cursor']===null,'daily resumes remaining rows and finishes pass');

// Handoff works even if destination is outside this invocation's two lanes.
$r=root();seed($r,'stage_daily',1);seed($r,'terminal_daily',2);seed($r,'terminal_historical',3);seed($r,'stage_daily',99);
$w=new MockWorld([row(1,'2026-12-03',4),row(2,'2026-12-03'),row(3,'2026-12-03')]);
$a=run($w,$r);check($a['handoff']['terminal_historical']['in']===1&&hasPending($r,'terminal_historical',1)&&!hasPending($r,'stage_daily',1),'handoff date plus stage P1 to P4');
check($a['handoff']['stage_historical']['in']===2&&hasPending($r,'stage_historical',2)&&hasPending($r,'stage_historical',3)&&!hasPending($r,'terminal_daily',2)&&!hasPending($r,'terminal_historical',3),'handoff P2 and P4 to P3');
check(hasPending($r,'stage_daily',99)&&$a['handoff']['stage_daily']['unclassified']===1,'missing source pending retained');
$b=run($w,$r,'historical');check(!$b['lanes']['stage_historical']['pending_records']&&!$b['lanes']['terminal_historical']['pending_records']&&$w->opps[1]['status']==='won','handoff destination actually reconciles');

// Interrupted transfer can leave duplicates, which merge idempotently.
$r=root();seed($r,'stage_daily',1,100);seed($r,'terminal_historical',1,200);$w=new MockWorld([row(1,'2026-12-03',4)]);
$a=run($w,$r);$p=state($r,'terminal_historical')->load()['pending']['1:1'];check(!hasPending($r,'stage_daily',1)&&$p['retry_at']===200&&$p['attempts']===1,'duplicate transfer merges conservatively');

// Ambiguous source, unknown stages and malformed IDs must not result in PUTs.
$r=root();$w=new MockWorld([row(1),row(2)]);$w->rows[1]['emails']=$w->rows[0]['emails'];$a=run($w,$r);check($a['ghl_requests']===0&&$a['lanes']['stage_daily']['identity_conflicts']===2&&hasPending($r,'stage_daily',1)&&hasPending($r,'stage_daily',2),'whole snapshot conflict before GHL');
$r=root();$w=new MockWorld([row(1),row(2),row(3)]);$w->rows[0]['etapa_id']='2junk';$w->rows[1]['proyecto_id']='1junk';$w->rows[2]['id']='03';$a=run($w,$r);check(!$a['ok']&&$a['stop_reason']==='capisoft_error'&&$a['capisoft_failure_reason']==='invalid_capisoft_row_scope'&&$a['ghl_requests']===0,'malformed numeric source never silently coerced');
$r=root();$w=new MockWorld([row(1)]);$w->rows[0]['etapa_id']='2junk';$a=run($w,$r);check($a['partition_stats']['unmapped_stage']===1&&$a['ghl_requests']===0,'unmapped stage still excluded by partition');

// CAPISoft failure leaves existing checkpoints alone and never reaches GHL.
$r=root();seed($r,'stage_daily',1);$old=state($r,'stage_daily')->load();$w=new MockWorld([row(1)]);$w->capiStatus=503;$a=run($w,$r);check(!$a['ok']&&$a['stop_reason']==='capisoft_error'&&$a['http']===503&&$w->fetches===1&&!$w->calls&&state($r,'stage_daily')->load()===$old,'failed source no stale writes or state advance');
$r=root();seed($r,'terminal_historical',7);file_put_contents(state($r,'terminal_historical')->path(),'{bad');$w=new MockWorld([row(1)]);$a=run($w,$r);check(!$a['ok']&&$a['stop_reason']==='storage_error'&&!$w->calls,'corrupt any lane fails closed before GHL');

// A later page failure must prevent all GHL calls and leave every checkpoint unchanged.
$r=root();$rows=[];for($i=1;$i<=401;++$i)$rows[]=row($i,'2026-12-03');$w=new MockWorld($rows);seed($r,'stage_daily',1);$old=state($r,'stage_daily')->load();$w->onFetch=static function($w){if($w->fetches===2)$w->capiStatus=503;};
$a=run($w,$r);check(!$a['ok']&&$a['stop_reason']==='capisoft_error'&&$a['capisoft_requests']===2&&$a['capisoft_pages']===0&&$a['fetch_id']===null&&!$w->calls&&state($r,'stage_daily')->load()===$old,'page two failure never processes page one');
$w->capiStatus=200;$w->onFetch=null;$a=run($w,$r);check($a['ok']&&$a['capisoft_fetches']===1&&$a['capisoft_requests']===2&&$a['capisoft_pages']===2&&$a['partition_stats']['total']===401&&$a['handoff']['stage_historical']['in']===1&&$a['ghl_requests']===0,'one validated multipage snapshot before handoff');

// Midnight guard on source fetch and between two real GHL requests.
$r=root();$w=new MockWorld([row(1)]);$w->onFetch=static function($w){$w->now=$w->now->modify('+1 day');};$a=run($w,$r);check($a['stop_reason']==='day_changed'&&!$w->calls,'midnight during fetch prevents old partition use');
$r=root();$w=new MockWorld([row(1)]);$w->fault=static function($w,$method){if($method==='POST')$w->now=$w->now->modify('+1 day');return null;};$a=run($w,$r);check($a['stop_reason']==='day_changed'&&$a['ghl_requests']===1&&!$w->puts&&hasPending($r,'stage_daily',1),'midnight during lookup defers before next request');
$w->fault=null;$w->now=$w->now->modify('+2 minutes');$a=run($w,$r,'historical');check($a['handoff']['stage_historical']['in']===1&&!hasPending($r,'stage_daily',1)&&!hasPending($r,'stage_historical',1),'midnight pending resumes via historical');

// Timeout after remote mutation: stop the whole group, persist marker, re-read.
$r=root();$w=new MockWorld([row(1),row(2,'2026-12-04',4)]);$w->opps[1]['assignedTo']='B';
$w->fault=static function($w,$method,$url,$p){if($method==='PUT'){$w->opps[1]['assignedTo']='A';return reply(0,[],28);}return null;};
$a=run($w,$r);check(!$a['ok']&&$a['stop_reason']==='write_error'&&array_keys($a['lanes'])===['stage_daily']&&hasPending($r,'stage_daily',1)&&count($w->puts)===1,'uncertain write stops later lane and persists pending');
$w->fault=null;$w->puts=[];$w->now=$w->now->modify('+2 minutes');$a=run($w,$r);check($a['ok']&&$a['lanes']['stage_daily']['pending_resolved']===1&&count($w->puts)===1&&$w->puts[0][1]===['status'=>'won'],'retry reads applied owner no repeat and resumes terminal');

// Preventive cooldown after a successful lookup or write must preserve pending.
$r=root();$w=new MockWorld([row(1),row(2,'2026-12-04',4)]);
$w->fault=static function($w,$method){if($method==='POST')return reply(200,['contacts'=>[['id'=>'c1']]])+['rate_limit_headers'=>['X-RateLimit-Max'=>'100','X-RateLimit-Remaining'=>'20','X-RateLimit-Interval-Milliseconds'=>'10000']];return null;};
$a=run($w,$r,'daily','dry_run');check($a['ok']&&$a['stop_reason']==='cooldown_required'&&$a['ghl_requests']===1&&$a['lanes']['stage_daily']['rate_limit_events']===0&&hasPending($r,'stage_daily',1,'dry_run')&&!$w->puts&&count($a['lanes'])===1,'preventive deferral journals pending without inventing 429');
$w->fault=null;$w->now=$w->now->modify('+2 minutes');$a=run($w,$r,'daily','dry_run');check($a['ok']&&!hasPending($r,'stage_daily',1,'dry_run')&&!$w->puts&&count($a['lanes'])===2,'preventive deferral resumes fresh and completes both lanes');
$r=root();$w=new MockWorld([row(1)]);$w->opps[1]['assignedTo']='B';
$w->fault=static function($w,$method,$url,$p){if($method==='PUT'){$w->opps[1]=array_replace($w->opps[1],$p);return reply(200,['opportunity'=>$w->opps[1]])+['rate_limit_headers'=>['X-RateLimit-Max'=>'100','X-RateLimit-Remaining'=>'0','X-RateLimit-Interval-Milliseconds'=>'10000']];}return null;};
$a=run($w,$r);check($a['stop_reason']==='cooldown_required'&&hasPending($r,'stage_daily',1)&&count($w->puts)===1&&$w->opps[1]['assignedTo']==='A','successful mock PUT with low quota leaves verification pending');
$w->fault=null;$w->puts=[];$w->now=$w->now->modify('+2 minutes');$a=run($w,$r);check($a['ok']&&!hasPending($r,'stage_daily',1)&&!$w->puts,'fresh retry verifies applied write without duplicate mutation');

// 429 is shared across invocations, no extra GHL request in later group.
$r=root();$w=new MockWorld([row(1),row(2,'2026-12-03',4)]);$w->fault=static function(){return reply(429,[],0,'120');};$a=run($w,$r);check($a['stop_reason']==='rate_limited'&&$a['ghl_requests']===1&&hasPending($r,'stage_daily',1),'rate limit persists pending and stops group');
$w->fault=null;$b=run($w,$r,'historical');check($b['stop_reason']==='cooldown_required'&&$b['ghl_requests']===0,'later historical respects shared cooldown');

// Daily exhaustion after an accepted mutation spans multiple invocations.
$r=root();$w=new MockWorld([row(1)]);$w->opps[1]['assignedTo']='B';
$w->fault=static function($w,$method,$url,$p){if($method==='PUT'){$w->opps[1]=array_replace($w->opps[1],$p);return reply(200,['opportunity'=>$w->opps[1]])+['rate_limit_headers'=>['X-RateLimit-Daily-Remaining'=>'0','X-RateLimit-Daily-Reset'=>'3600000']];}return null;};
$a=run($w,$r);check($a['ok']&&$a['stop_reason']==='cooldown_required'&&hasPending($r,'stage_daily',1)&&count($w->puts)===1&&$w->opps[1]['assignedTo']==='A'&&$a['lanes']['stage_daily']['rate_limit_events']===0,'daily exhaustion after accepted mock PUT persists verification pending');
$w->fault=null;$w->puts=[];$w->now=$w->now->modify('+2 minutes');$a=run($w,$r);check($a['stop_reason']==='cooldown_required'&&$a['ghl_requests']===0&&hasPending($r,'stage_daily',1),'daily cooldown outlives normal pending retry interval');
$w->now=$w->now->modify('+60 minutes');$a=run($w,$r);check($a['ok']&&!hasPending($r,'stage_daily',1)&&!$w->puts,'daily cooldown expiry verifies accepted write without repeating it');
$r=root();$w=new MockWorld([row(1)]);$w->fault=static function(){return reply(429)+['rate_limit_headers'=>['X-RateLimit-Daily-Remaining'=>'0','X-RateLimit-Daily-Reset'=>'3600000']];};$a=run($w,$r,'daily','dry_run');check($a['stop_reason']==='rate_limited'&&$a['ghl_requests']===1&&hasPending($r,'stage_daily',1,'dry_run'),'daily 429 uses existing pending and rate limit path');
$w->fault=null;$w->now=$w->now->modify('+2 minutes');$a=run($w,$r,'historical','dry_run');check($a['stop_reason']==='cooldown_required'&&$a['ghl_requests']===0&&!$w->puts,'daily 429 stops later historical group beyond fallback window');

// Duplicate group and project snapshot lock avoid even a second CAPISoft GET.
$r=root();mkdir($r.'/coordination',0700);$coord=new PriorityCoordinator($r.'/coordination','loc',1,'daily',$config['coordination']);$coord->start();$w=new MockWorld([row(1)]);$a=run($w,$r);check($a['stop_reason']==='lock_busy'&&$w->fetches===0,'duplicate group before source fetch');$coord->close();
$r=root();$fp=fopen($r.'/snapshot-project-1.lock','c+b');flock($fp,LOCK_EX);$w=new MockWorld([row(1)]);$a=run($w,$r);check($a['stop_reason']==='lock_busy'&&$w->fetches===0,'snapshot lock prevents competing source snapshot');flock($fp,LOCK_UN);fclose($fp);

// Crash window between remote success and post-write checkpoint: pre-journal remains.
$r=root();$store=state($r,'stage_daily');mkdir($r.'/logs',0700);$log=new JsonlLogger($r.'/logs',1,'stage_daily','productive');$log->start();$m=new RunMetrics('productive',20);$w=new MockWorld([row(1)]);$w->opps[1]['assignedTo']='B';
try {LaneRunner::run($store,$w->rows,'2026-12-04','stage_daily','productive',new RequestBudget(20),$m,$log,static function()use($w){$w->opps[1]['assignedTo']='A';throw new RuntimeException('simulated interruption');},static function(){return ['decision'=>'ready'];},static function()use($w){return $w->now->getTimestamp();},$config['runner'],30);throw new RuntimeException('FAIL expected interruption');}catch(RuntimeException $e){check($e instanceof SyncV3\RunnerEngineFailure&&hasPending($r,'stage_daily',1)&&$store->load()['pending']['1:1']['reason']==='in_progress','pre-journal survives interruption before result commit');}
$w->now=$w->now->modify('+2 minutes');$a=run($w,$r);check($a['ok']&&$a['lanes']['stage_daily']['pending_resolved']===1&&!$w->puts,'recovery confirms already applied state');

// Priority intent is already visible while Daily fetch is running.
$r=root();$w=new MockWorld([row(1,'2026-12-03')]);mkdir($r.'/coordination',0700);$daily=new PriorityCoordinator($r.'/coordination','loc',2,'daily',$config['coordination']);$daily->start();$a=run($w,$r,'historical');check($a['stop_reason']==='priority_yield'&&$a['ghl_requests']===0&&$a['lanes']['stage_historical']['priority_yields']===1,'higher priority prevents historical admission');$daily->close();

// A retry backlog must leave capacity for new candidates where possible.
$r=root();$rows=[];for($i=1;$i<=17;++$i)$rows[]=row($i);$w=new MockWorld($rows);
for($i=1;$i<=12;++$i){seed($r,'stage_daily',$i);$w->opps[$i]['pipelineId']='other';}
$a=run($w,$r);$s=state($r,'stage_daily')->load();check($a['lanes']['stage_daily']['retries_attempted']===5&&$a['lanes']['stage_daily']['already_aligned']===5&&$a['ghl_requests']===20&&count($s['pending'])===12,'retry backlog preserves capacity for fresh scan');
check($s['pending']['1:1']['attempts']===2&&$s['pending']['1:1']['retry_at']===$w->now->getTimestamp()+600,'repeated review cases back off');
$r=root();$w=new MockWorld([row(1)]);$w->rows[0]['responsable_id']='63junk';$w->opps[1]['assignedTo']='B';$a=run($w,$r);check(!$w->puts&&$a['lanes']['stage_daily']['owner_mapping_missing']===1&&hasPending($r,'stage_daily',1),'malformed owner id cannot select mapped owner');
$r=root();$w=new MockWorld([row(1)]);$w->opps[1]['assignedTo']='B';$w->fault=static function($w,$method,$url){if($method==='GET'&&strpos($url,'/opportunities/')!==false){$opp=$w->opps[1];unset($opp['contactId']);return reply(200,['opportunity'=>$opp]);}return null;};$a=run($w,$r);check(!$w->puts&&$a['lanes']['stage_daily']['lookup_errors']===1,'stage direct prewrite contact relation required');
$r=root();$w=new MockWorld([row(1)]);$w->opps[1]['assignedTo']='B';$w->fault=static function($w,$method,$url){if($method==='GET'&&strpos($url,'/opportunities/')!==false)$w->now=$w->now->modify('+1 day');return null;};$a=run($w,$r);check($a['stop_reason']==='day_changed'&&$a['ghl_requests']===3&&!$w->puts&&$a['lanes']['stage_daily']['writes_failed']===0&&hasPending($r,'stage_daily',1),'midnight immediately before PUT prevents transport');

// Partial owner update at 429, then after shared cooldown only remaining owner.
$r=root();$w=new MockWorld([row(1),row(2,'2026-12-04',4)]);$w->contacts[1]['assignedTo']='B';$w->opps[1]['assignedTo']='B';
$w->fault=static function($w,$method,$url,$p){if($method==='PUT'&&strpos($url,'/opportunities/o1')!==false)return reply(429,[],0,'120');return null;};
$a=run($w,$r);check($a['stop_reason']==='rate_limited'&&$w->contacts[1]['assignedTo']==='A'&&$w->opps[1]['assignedTo']==='B'&&hasPending($r,'stage_daily',1)&&$a['lanes']['stage_daily']['writes_succeeded']===1,'partial owner result durable after rate limit');
$w->fault=null;$w->puts=[];$w->now=$w->now->modify('+61 seconds');$a=run($w,$r);check($a['stop_reason']==='cooldown_required'&&!$w->puts,'retry cannot bypass shared cooldown');
$w->now=$w->now->modify('+60 seconds');$a=run($w,$r);check($a['ok']&&$w->opps[1]['assignedTo']==='A'&&count($w->puts)===2&&$w->puts[0][1]===['assignedTo'=>'A']&&strpos($w->puts[0][0],'/opportunities/o1')!==false&&$w->puts[1][1]===['status'=>'won'],'after cooldown only remaining owner and terminal changes');

// Simulated external revision advance AFTER remote acknowledgement. Never
// continue with a stale state revision; the pre-journal ID remains recoverable.
$r=root();$w=new MockWorld([row(1),row(2,'2026-12-04',4)]);$w->opps[1]['assignedTo']='B';
$w->fault=static function($w,$method,$url,$payload)use($r){if($method==='PUT'&&strpos($url,'/opportunities/o1')!==false){$w->opps[1]['assignedTo']='A';$store=state($r,'stage_daily');$s=$store->load();$store->save($s,$s['revision']);return reply(200,['opportunity'=>$w->opps[1]]);}return null;};
$a=run($w,$r);check(!$a['ok']&&$a['stop_reason']==='storage_error'&&count($w->puts)===1&&hasPending($r,'stage_daily',1)&&$a['lanes']['stage_daily']['pending_records']===1,'stale checkpoint after write stops group and retains marker');
$w->fault=null;$w->puts=[];$w->now=$w->now->modify('+2 minutes');$a=run($w,$r);check($a['ok']&&!hasPending($r,'stage_daily',1)&&count($w->puts)===1&&$w->puts[0][1]===['status'=>'won'],'storage recovery never repeats already applied owner');

// Public/repository storage prohibited, production CLI deliberately disabled.
try{new SyncRunner($config,dirname(__DIR__,3),new CapisoftClient(new HttpClient([$w,'capi']),'mock'),new HttpClient([$w,'ghl']),'mock');throw new RuntimeException('FAIL private root');}catch(InvalidArgumentException $e){check($e->getMessage()==='private_root_inside_web_tree','reject repository storage');}
check(SyncV3\syncCli(['cron','--mode=productive'],$config,'daily')===2,'productive CLI activation disabled');
check(SyncV3\syncCli(['cron','--mode=invalid'],$config,'daily')===2,'unknown CLI mode rejected');
echo 'ALL SYNC RUNNER TESTS PASSED',PHP_EOL;
