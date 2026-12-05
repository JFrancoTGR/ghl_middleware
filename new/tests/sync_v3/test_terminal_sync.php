<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(403); exit; }
require_once dirname(__DIR__,2).'/lib/sync_v3/terminal_sync.php';
use SyncV3\{HttpClient,GhlClient,RequestBudget,IdentityIndex,IdentityResolver,TerminalEngine,RunMetrics};
function check(bool $ok,string $label): void { if (!$ok) throw new RuntimeException('FAIL '.$label); echo 'PASS '.$label.PHP_EOL; }
function reply(int $http,array $body=[],int $errno=0,?string $retry=null): array { return ['status'=>$http,'body'=>json_encode($body,JSON_THROW_ON_ERROR),'errno'=>$errno,'retry_after'=>$retry]; }
$config=['project_id'=>1,'ghl_location_id'=>'loc','ghl_pipeline_id'=>'pipe','ghl_stage_field_id'=>'cf','stage_map'=>[1=>'s1',2=>'s2'],'owner_map'=>[63=>'A'],'terminal_map'=>[4=>'won',5=>'lost',6=>'abandoned']];
$row=['id'=>1,'clave'=>'1','proyecto_id'=>1,'prospecto_id'=>1,'emails'=>'mock@example.invalid','telefonos'=>'','etapa_id'=>4,'etapa'=>'Vendido','responsable_id'=>63];
// Stateful mock only. No network or environment credentials. Any unexpected write fails.
final class TerminalCRM {
    public array $contact=['id'=>'c1','locationId'=>'loc','assignedTo'=>'B','customFields'=>[['id'=>'cf','value'=>'1|2|Seguimiento']]];
    public array $opp=['id'=>'o1','contactId'=>'c1','pipelineId'=>'pipe','locationId'=>'loc','status'=>'open','pipelineStageId'=>'s2','assignedTo'=>'B'];
    public array $other=[]; public array $calls=[]; public array $puts=[];
    public bool $ambiguous=false; public bool $missing=false; public bool $hideStatus=false; public bool $splitContract=false;
    public $fault=null;
    public function __invoke($method,$url,$headers,$body) {
        $p=$body===null?null:json_decode($body,true,512,JSON_THROW_ON_ERROR);
        $this->calls[]=[$method,$url,$p];
        if ($method==='PUT') {
            if ($url!=='https://services.leadconnectorhq.com/opportunities/o1') throw new LogicException('unexpected write target');
            if (!is_array($p)||array_keys($p)!==['status']||!in_array($p['status'],['won','lost','abandoned'],true)) throw new LogicException('unexpected write field');
            $this->puts[]=$p;
        }
        if ($this->fault!==null&&($r=($this->fault)($this,$method,$url,$p))!==null) return $r;
        if ($method==='POST') {
            if ($this->splitContract) {
                $o=$this->opp;unset($o['assignedTo'],$o['contactId'],$o['locationId']);
                return reply(200,['contacts'=>[$this->contact+['opportunities'=>array_merge([$o],$this->other)]],'total'=>1]);
            }
            return reply(200,['contacts'=>$this->missing?[]:($this->ambiguous?[['id'=>'c1'],['id'=>'c2']]:[['id'=>'c1']])]);
        }
        if ($method==='GET') {
            if (strpos($url,'/contacts/')===false) return reply(200,['opportunity'=>$this->opp]);
            if ($this->splitContract) return reply(200,['contact'=>$this->contact]);
            $o=$this->opp; if ($this->hideStatus) unset($o['status']);
            return reply(200,['contact'=>$this->contact+['opportunities'=>array_merge([$o],$this->other)]]);
        }
        if ($method!=='PUT') throw new LogicException('unexpected method');
        $this->opp=array_replace($this->opp,$p);return reply(200,['opportunity'=>$this->opp]);
    }
}
function runTerminal(TerminalCRM $f,array $row,int $limit=10,string $mode='productive',?callable $guard=null,?array $all=null,?array $cfg=null): array {
    global $config; $cfg=$cfg??$config;
    $b=new RequestBudget($limit);$g=new GhlClient(new HttpClient($f),$b,'mock','loc',$mode,$cfg);
    $resolver=new IdentityResolver($g,new IdentityIndex(1,$all??[$row]),'pipe','loc');
    $r=(new TerminalEngine($g,$resolver,$cfg))->reconcile($row,$guard);
    $m=new RunMetrics($mode,$limit);$m->recordTerminalResult($r);$m->captureBudget($b);
    return [$r,$b->used(),$m->summary()];
}
foreach ($config['terminal_map'] as $id=>$target) foreach (['open','won','lost','abandoned'] as $initial) {
    $f=new TerminalCRM();$f->opp['status']=$initial;$originalContact=$f->contact;$originalOpp=$f->opp;
    [$r,$used,$m]=runTerminal($f,array_replace($row,['etapa_id'=>$id]));$same=$initial===$target;
    check($r['decision']===($same?'already_aligned':'changed')&&$r['fully_synced']&&$r['status_before']===$initial&&$r['status_after']===$target&&$f->opp['status']===$target&&$f->puts===($same?[]:[['status'=>$target]])&&$used===($same?2:5),"transition $initial -> $target");
    check($f->contact===$originalContact&&$f->opp===array_replace($originalOpp,['status'=>$target])&&$m['records_processed']===1&&$m['changes_applied']===($same?0:1)&&$m['already_aligned']===($same?1:0)&&$m['writes_succeeded']===($same?0:1)&&$m['owner_checks']===0,'status only and metrics');
}
foreach ([['etapa_id'=>2],['etapa_id'=>999],['etapa_id'=>'4bad'],['etapa_id'=>4.2],['proyecto_id'=>2]] as $change) {
    $f=new TerminalCRM();[$r,$used]=runTerminal($f,array_replace($row,$change));check($r['decision']==='unmapped_stage'&&$used===0&&!$f->puts,'unmapped or malformed source blocked');
}
$f=new TerminalCRM();[$r]=runTerminal($f,array_replace($row,['etapa_id'=>'4','proyecto_id'=>'1']));check($r['fully_synced'],'canonical numeric source strings accepted');
foreach ([[4=>'open'],[1=>'won'],[4=>'unknown'],[]] as $bad) {
    $f=new TerminalCRM();try {runTerminal($f,$row,10,'productive',null,null,array_replace($config,['terminal_map'=>$bad]));throw new RuntimeException('FAIL expected invalid config');}
    catch (InvalidArgumentException $e) {check($e->getMessage()==='invalid_terminal_config'&&!$f->calls,'invalid terminal mapping rejected');}
}
$f=new TerminalCRM();$f->ambiguous=true;[$r]=runTerminal($f,$row);check($r['decision']==='ambiguous_contact'&&!$f->puts,'ambiguous contact blocked');
$f=new TerminalCRM();$f->other=[['id'=>'o2','pipelineId'=>'pipe','status'=>'open']];[$r]=runTerminal($f,$row);check($r['decision']==='ambiguous_opportunity'&&!$f->puts,'ambiguous opportunity blocked');
$f=new TerminalCRM();$f->missing=true;[$r]=runTerminal($f,$row);check($r['decision']==='contact_not_found'&&!$f->puts,'missing contact is not write candidate');
$f=new TerminalCRM();$f->opp['pipelineId']='other';[$r]=runTerminal($f,$row);check($r['decision']==='opportunity_not_found'&&!$f->puts,'foreign pipeline not selected');
$f=new TerminalCRM();[$r,$used,$m]=runTerminal($f,$row,10,'productive',null,[$row,array_replace($row,['id'=>2,'etapa_id'=>6])]);check($r['decision']==='identity_conflict'&&$used===0&&$m['identity_conflicts']===1,'source conflict blocks before API');
$f=new TerminalCRM();$f->other=[['id'=>'o2','pipelineId'=>'other','status'=>'open','assignedTo'=>'C']];[$r]=runTerminal($f,$row);check($r['fully_synced']&&$f->puts===[['status'=>'won']]&&$f->contact['assignedTo']==='B','shared contact untouched');
$f=new TerminalCRM();$f->hideStatus=true;[$r,$used]=runTerminal($f,$row);check($r['fully_synced']&&$used===5,'missing embedded status resolved by direct GET');
foreach (['missing','unknown'] as $case) {
    $f=new TerminalCRM(); if ($case==='missing') unset($f->opp['status']);else $f->opp['status']='unknown';
    [$r]=runTerminal($f,$row);check($r['decision']==='invalid_response'&&!$f->puts,'invalid direct status '.$case);
}
foreach (['pipelineId'=>'other','contactId'=>'other','locationId'=>'other','id'=>'wrong','status'=>'weird','missing_contact'=>null] as $key=>$value) {
    $f=new TerminalCRM();$f->fault=static function($f,$method,$url,$p)use($key,$value){if($method==='GET'&&strpos($url,'/opportunities/')!==false){$o=$f->opp;if($key==='missing_contact')unset($o['contactId']);else $o[$key]=$value;return reply(200,['opportunity'=>$o]);}return null;};
    [$r]=runTerminal($f,$row);check($r['decision']==='invalid_response'&&!$f->puts,'prewrite scope or status rejects '.$key);
}
$f=new TerminalCRM();$f->fault=static function($f,$method,$url,$p){if($method==='GET'&&strpos($url,'/opportunities/')!==false)$f->opp['status']='won';return null;};[$r,$used]=runTerminal($f,$row);check($r['decision']==='already_aligned'&&$used===3&&!$f->puts,'fresh status avoids redundant write');
$f=new TerminalCRM();[$r,$used,$m]=runTerminal($f,$row,3,'dry_run');check($r['decision']==='dry_run_planned'&&!$r['fully_synced']&&$r['operations_simulated']===1&&$used===3&&!$f->puts&&$m['dry_run_planned']===1&&$m['writes_succeeded']===0,'dry run status plan no PUT');
foreach ([2,3,4] as $limit) {
    $f=new TerminalCRM();[$r,$used,$m]=runTerminal($f,$row,$limit);
    check(!$r['fully_synced']&&$r['stop_reason']==='budget_exhausted'&&$used===$limit&&count($f->puts)===($limit===4?1:0)&&$m['changes_applied']===0,'budget boundary '.$limit);
    if ($limit===4) { $f->puts=[];[$r]=runTerminal($f,$row);check($r['decision']==='already_aligned'&&!$f->puts,'retry confirms prior acknowledged write'); }
}
$f=new TerminalCRM();$f->fault=static function($f,$method){return $method==='PUT'?reply(429,[],0,'30'):null;};[$r,$used,$m]=runTerminal($f,$row);check($r['decision']==='pending'&&$r['http']===429&&$r['retry_after']==='30'&&$used===4&&$m['rate_limit_events']===1&&$m['changes_applied']===0,'write 429 defers and preserves retry-after');
$f=new TerminalCRM();$n=0;$f->fault=static function($f,$method,$url)use(&$n){if($method==='GET'&&strpos($url,'/opportunities/')!==false&&++$n===2)return reply(429,[],0,'40');return null;};[$r,$used,$m]=runTerminal($f,$row);check($r['decision']==='verification_required'&&$r['http']===429&&$r['retry_after']==='40'&&$r['writes_succeeded']===1&&$m['rate_limit_events']===1&&$m['changes_applied']===0,'verification 429 retains pending');
$f=new TerminalCRM();$f->fault=static function($f,$method){if($method==='PUT')return reply(422,[]);return null;};[$r,$used,$m]=runTerminal($f,$row);check(!$r['fully_synced']&&$r['writes_failed']===1&&$m['changes_applied']===0&&$used===4,'explicit rejection not verified');
$f=new TerminalCRM();$f->fault=static function($f,$method,$url,$p){if($method==='PUT'){$f->opp=array_replace($f->opp,$p);return reply(0,[],28);}return null;};[$r,$used,$m]=runTerminal($f,$row);check($r['decision']==='verification_required'&&$r['writes_failed']===1&&$m['changes_applied']===0&&$used===4,'timeout possibly applied is not success');
$f->fault=null;$f->puts=[];[$r]=runTerminal($f,$row);check($r['decision']==='already_aligned'&&!$f->puts,'fresh retry after timeout does not repeat write');
$f=new TerminalCRM();$f->fault=static function($f,$method,$url,$p){if($method==='PUT')return reply(200,['opportunity'=>array_replace($f->opp,$p)]);return null;};[$r,$used,$m]=runTerminal($f,$row);check($r['decision']==='verification_required'&&$r['stop_reason']==='post_write_mismatch'&&$r['writes_succeeded']===1&&$m['changes_applied']===0,'acknowledgement without final status not success');
foreach ([1,2,3,4] as $stop) {
    $f=new TerminalCRM();$n=0;[$r,$used,$m]=runTerminal($f,$row,10,'productive',static function()use(&$n,$stop){return ++$n<$stop;});
    check(!$r['fully_synced']&&$r['stop_reason']==='priority_yield'&&$m['priority_yields']===1&&count($f->puts)===($stop===4?1:0),'priority yield boundary '.$stop);
}
$f=new TerminalCRM();$f->splitContract=true;$f->opp['status']='won';[$r,$used]=runTerminal($f,$row,12,'dry_run');
check($r['decision']==='already_aligned'&&$r['fully_synced']&&$used===2&&!$f->puts,'split contract aligned terminal uses lookup only');
$f=new TerminalCRM();$f->splitContract=true;[$r,$used]=runTerminal($f,$row,12,'dry_run');
check($r['decision']==='dry_run_planned'&&$r['operations_simulated']===1&&$used===3&&!$f->puts,'split contract terminal simulation validates direct opportunity');
$f=new TerminalCRM();$f->splitContract=true;[$r,$used]=runTerminal($f,$row,12);
check($r['decision']==='changed'&&$r['fully_synced']&&$used===5&&$f->puts===[['status'=>'won']],'split contract terminal verifies status only');
$f=new TerminalCRM();$f->splitContract=true;$f->fault=static function($f,$method,$url){if($method==='GET'&&strpos($url,'/opportunities/')!==false)return reply(200,['opportunity'=>array_replace($f->opp,['contactId'=>'other'])]);return null;};[$r]=runTerminal($f,$row);
check($r['decision']==='invalid_response'&&!$f->puts,'split contract terminal rejects mismatched contact');
echo 'ALL TERMINAL TESTS PASSED',PHP_EOL;
