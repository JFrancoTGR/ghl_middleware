<?php
declare(strict_types=1);
// Local integration QA. No real HTTP transport, tokens or production storage.
if (PHP_SAPI!=='cli'||$argc!==2) exit(2);
$repo=realpath($argv[1]);if ($repo===false) exit(2);
require_once $repo.'/new/lib/sync_v3/sync_runner.php';
use SyncV3\{HttpClient,CapisoftClient,SyncRunner,CheckpointStore,ServiceMemoryStore,PriorityCoordinator,SnapshotHandoff,AdaptiveRuntimeSession,DynamicIntent};
$n=0;$roots=[];$locks=[];$rc=0;
function check(bool $ok,string $label):void {global $n;if(!$ok)throw new RuntimeException($label);++$n;echo "PASS | $label\n";}
function reply(int $http,array $body=[],int $errno=0,?string $retry=null):array {return ['status'=>$http,'body'=>json_encode($body,JSON_THROW_ON_ERROR),'errno'=>$errno,'retry_after'=>$retry];}
function root():string {global $roots;$p=sys_get_temp_dir().'/sync-v3-d5-pilot-'.bin2hex(random_bytes(8));if(!mkdir($p,0700))throw new RuntimeException('fixture_root');$roots[]=$p;return $p;}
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
function run(World $w,string $root,array $cfg,string $group='daily',string $mode='productive',bool $adaptive=true):array {
    $runner=new SyncRunner($cfg,$root,new CapisoftClient(new HttpClient([$w,'capi']),'mock'),new HttpClient([$w,'ghl']),'mock',static fn()=>$w->now,$adaptive?[1,2,5,12,13,19]:null);return $runner->run($group,$mode);
}
function provision(string $r,array $cfg,string $mode='productive'):void{mkdir($r.'/coordination',0700);$s=new AdaptiveRuntimeSession($r.'/coordination','loc',1,$mode,$cfg['coordination'],[1,2,5,12,13,19]);$s->provision();}
function ledger(string $r):array{return json_decode(file_get_contents($r.'/coordination/location-'.hash('sha256','loc').'/adaptive-service-ledger.json'),true,32,JSON_THROW_ON_ERROR);}
function seed(string $r,World $w,string $lane):void{$s=new ServiceMemoryStore($r,'loc',1,$lane,'productive');$now=$w->now->getTimestamp();for($t=$now-3600;$t<=$now-300;$t+=300)$s->observe($t,true);}
try {
    umask(0077);
    $cfg=array_replace(require $repo.'/new/lib/sync_v3/defaults.php',['project_id'=>1,'ghl_location_id'=>'loc','ghl_pipeline_id'=>'pipe','ghl_stage_field_id'=>'cf','stage_map'=>[1=>'s1',2=>'s2'],'owner_map'=>[63=>'A',65=>'B'],'terminal_map'=>[4=>'won',5=>'lost',6=>'abandoned'],'runner'=>['admission_wait_ms'=>30,'retry_seconds'=>60,'review_retry_seconds'=>300]]);
    $cfg['coordination']['min_request_interval_ms']=0;$cfg['coordination']['demand_aware_admission']=true;$cfg['coordination']['service_memory_enabled']=true;
    $off=$cfg;$cfg['coordination']['adaptive_priority_enabled']=true;
    $r0=root();$r1=root();provision($r1,$cfg);$rows=[row(1),row(2,'2026-12-04',4)];$w0=new World($rows);$w1=new World($rows);$w0->opps[1]['pipelineStageId']=$w1->opps[1]['pipelineStageId']='s1';
    $a0=run($w0,$r0,$off,adaptive:false);$a1=run($w1,$r1,$cfg);
    check($a0['ok']&&$a1['ok'],'nominal and adaptive daily complete');
    check($w0->calls===$w1->calls&&$w0->puts===$w1->puts&&$w0->fetches===$w1->fetches,'daily same HTTP operations');
    check($a1['adaptive']['reservations']===$a1['ghl_requests']&&$a1['adaptive']['grants_opened']===2,'daily reservations match actual budget');
    check($a1['adaptive']['effective_grants']===2&&$a1['adaptive']['promoted_reservations']===0,'daily effective grants, no promotion');
    foreach(['stage_daily','terminal_daily'] as $lane){check((new CheckpointStore($r0.'/state',1,$lane,'productive'))->load()===(new CheckpointStore($r1.'/state',1,$lane,'productive'))->load(),"$lane identical checkpoint");}
    check(ledger($r1)['grant']===null,'daily grant closed');
    $r=root();$w=new World([row(1)]);$a=run($w,$r,$cfg);check(!$a['ok']&&$w->fetches===0&&$w->calls===[],'missing contract refuses before API');
    $r=root();provision($r,$cfg);$w=new World([row(1)]);$a=run($w,$r,$cfg,'daily','dry_run');check(!$a['ok']&&$w->fetches===0&&$w->calls===[],'mixed mode refuses before API');
    $r=root();provision($r,$cfg);$w=new World([row(1)]);$a=run($w,$r,$off,adaptive:false);check(!$a['ok']&&$w->fetches===0&&$w->calls===[],'nominal refuses provisioned root');
    $r=root();provision($r,$cfg);$w=new World([]);$a=run($w,$r,$cfg);check($a['ok']&&$a['ghl_requests']===0&&$a['adaptive']['grants_opened']===0,'idle lane no grant or API');
    $r=root();provision($r,$cfg);$w=new World([row(3,'2026-12-03'),row(4,'2026-12-03')]);seed($r,$w,'stage_historical');$a=run($w,$r,$cfg,'historical');
    check($a['ok']&&$a['stop_reason']==='priority_yield','promoted lane safely yields after effective service');
    check($a['adaptive']['effective_grants']===1&&$a['adaptive']['promoted_reservations']===2&&$a['ghl_requests']===2,'promoted service revokes before next record');
    check(ledger($r)['grant']===null,'promoted grant closed');
    check((new ServiceMemoryStore($r,'loc',1,'stage_historical','productive'))->load()['last_effective_service_at']===$w->now->getTimestamp(),'effective memory persists after release');
    // Durable due retry must be able to use nominal budget, avoiding a repeated 5-request cap.
    $r=root();provision($r,$cfg);$w=new World([row(3,'2026-12-03')]);seed($r,$w,'stage_historical');mkdir($r.'/state',0700);$st=new CheckpointStore($r.'/state',1,'stage_historical','productive');$s=$st->load();$s=\SyncV3\Checkpoint::defer($s,3,'priority_yield',$w->now->getTimestamp());$st->save($s,$s['revision']);
    $a=run($w,$r,$cfg,'historical');check($a['ok']&&$a['adaptive']['promoted_reservations']===0&&$a['ghl_requests']===2,'due durable retry uses nominal service');
    check((new CheckpointStore($r.'/state',1,'stage_historical','productive'))->load()['pending']===[],'retry resolves durable pending');
    // No real write even if productive mode is used with the mock transport.
    $r=root();provision($r,$cfg,'dry_run');$w=new World([row(1)]);$w->opps[1]['pipelineStageId']='s1';$a=run($w,$r,$cfg,'daily','dry_run');check($a['ok']&&$w->puts===[]&&$a['adaptive']['effective_grants']===0,'dry-run simulation isolated');
    echo "\n========== D5 RUNNER PILOT QA SUMMARY ==========\nAssertions passed: $n\nRESULT: PASS\n";
}catch(Throwable $e){fwrite(STDERR,"FAIL | ".$e->getMessage()."\nAssertions passed: $n\nRESULT: FAIL\n");$rc=1;}finally{foreach(array_reverse($roots) as $r)if(is_dir($r))rmTree($r);}exit($rc);
