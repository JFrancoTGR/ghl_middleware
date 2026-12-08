<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(403); exit; }
require_once dirname(__DIR__,2).'/lib/sync_v3/stage_sync.php';
use SyncV3\{HttpClient,GhlClient,RequestBudget,IdentityIndex,IdentityResolver,StageEngine,RunMetrics};
function check(bool $ok,string $label): void { if (!$ok) throw new RuntimeException('FAIL '.$label); echo 'PASS '.$label.PHP_EOL; }
function reply(int $http,array $body=[],int $errno=0,?string $retry=null): array { return ['status'=>$http,'body'=>json_encode($body,JSON_THROW_ON_ERROR),'errno'=>$errno,'retry_after'=>$retry]; }
$config=['project_id'=>1,'ghl_location_id'=>'loc','ghl_pipeline_id'=>'pipe','ghl_stage_field_id'=>'cf','stage_map'=>[1=>'s1',2=>'s2'],'owner_map'=>[63=>'A',65=>'B'],'terminal_map'=>[4=>'won',5=>'lost',6=>'abandoned']];
$row=['id'=>1,'clave'=>'1','proyecto_id'=>1,'prospecto_id'=>1,'emails'=>'mock@example.invalid','telefonos'=>'','etapa_id'=>2,'etapa'=>'Seguimiento','responsable_id'=>63];
// Stateful simulated CRM: PUT changes state, subsequent GET sees state. Optional
// fault can override a response or mutate state as a simulated workflow side effect.
final class FakeCRM {
    public array $contact=['id'=>'c1','locationId'=>'loc','assignedTo'=>'A','customFields'=>[['id'=>'cf','value'=>'1|2|Seguimiento']]];
    public array $opp=['id'=>'o1','contactId'=>'c1','pipelineId'=>'pipe','locationId'=>'loc','status'=>'open','pipelineStageId'=>'s2','assignedTo'=>'A'];
    public array $other=[]; public array $calls=[]; public array $puts=[];
    public bool $hideOwner=false; public bool $ambiguous=false; public bool $splitContract=false; public $fault=null;
    public function __invoke($method,$url,$headers,$body) {
        $payload=$body===null?null:json_decode($body,true,512,JSON_THROW_ON_ERROR);
        $this->calls[]=[$method,$url,$payload];
        if ($method==='PUT') $this->puts[]=[$url,$payload];
        if ($this->fault!==null && ($r=($this->fault)($this,$method,$url,$payload))!==null) return $r;
        if ($method==='POST') {
            if ($this->splitContract) {
                $o=$this->opp;unset($o['assignedTo'],$o['assignedUserId'],$o['contactId'],$o['locationId']);
                return reply(200,['contacts'=>[$this->contact+['opportunities'=>array_merge([$o],$this->other)]],'total'=>1,'traceId'=>'mock-trace']);
            }
            return reply(200,['contacts'=>$this->ambiguous?[['id'=>'c1'],['id'=>'c2']]:[['id'=>'c1']]]);
        }
        $isContact=strpos($url,'/contacts/')!==false;
        if ($method==='GET') {
            if (!$isContact) return reply(200,['opportunity'=>$this->opp]);
            if ($this->splitContract) return reply(200,['contact'=>$this->contact]);
            $o=$this->opp;if ($this->hideOwner) unset($o['assignedTo'],$o['assignedUserId']);
            return reply(200,['contact'=>$this->contact+['opportunities'=>array_merge([$o],$this->other)]]);
        }
        if ($isContact) {
            if (isset($payload['customFields'])) $this->contact['customFields']=[['id'=>'cf','value'=>$payload['customFields'][0]['fieldValue']]];
            else $this->contact=array_replace($this->contact,$payload);
            return reply(200,['contact'=>$this->contact]);
        }
        $this->opp=array_replace($this->opp,$payload);return reply(200,['opportunity'=>$this->opp]);
    }
}
function runStage(FakeCRM $crm,array $row,int $limit=20,string $mode='productive',?callable $guard=null,?array $all=null): array {
    global $config;
    $b=new RequestBudget($limit);$ghl=new GhlClient(new HttpClient($crm),$b,'mock','loc',$mode,$config);
    $resolver=new IdentityResolver($ghl,new IdentityIndex(1,$all??[$row]),'pipe','loc');
    $r=(new StageEngine($ghl,$resolver,$config))->reconcile($row,$guard);
    $m=new RunMetrics($mode,$limit);$m->recordStageResult($r);$m->captureBudget($b);
    return [$r,$b->used(),$m->summary()];
}
function fields(FakeCRM $crm): array { return array_map(static function($op){return array_key_first($op[1]);},$crm->puts); }
$f=new FakeCRM();[$r,$used,$m]=runStage($f,$row);
check($r['decision']==='already_aligned'&&$r['fully_synced']&&$used===2&&!$f->puts,'aligned uses lookup only');
check($m['owners_aligned']===1&&$m['owners_verifiable']===1&&$m['writes_succeeded']===0,'aligned owner metrics');
foreach (['won','lost'] as $status) { $f=new FakeCRM();$f->opp['status']=$status;$f->contact['assignedTo']='B';[$r]=runStage($f,$row);check($r['decision']==='protected_status'&&!$f->puts,'protected '.$status); }
$f=new FakeCRM();$f->opp['pipelineStageId']='s1';[$r,$used,$m]=runStage($f,$row);check($r['fully_synced']&&fields($f)===['pipelineStageId']&&$used===6,'stage only plus fresh verification');
foreach ([['B','A',1,true],['A','B',1,true],['B','B',2,false],['B','C',2,true],['','A',1,true],['A','',1,true]] as [$co,$oo,$n,$div]) {
    $f=new FakeCRM();$f->contact['assignedTo']=$co;$f->opp['assignedTo']=$oo;[$r,$used,$m]=runStage($f,$row);
    check($r['fully_synced']&&$f->contact['assignedTo']==='A'&&$f->opp['assignedTo']==='A'&&count($f->puts)===$n&&$r['owner_pair_divergent']===$div,'owner matrix '.($co?:'empty').'/'.($oo?:'empty'));
    check($m['owner_source_mismatches']===1&&$m['owner_integrity_restored']===1&&$m['owner_divergences']===($div?1:0),'owner integrity metrics');
}
$f=new FakeCRM();$f->hideOwner=true;[$r,$used]=runStage($f,$row);check($r['fully_synced']&&$used===3&&!$f->puts,'missing embedded owner reads direct without PUT');
$f=new FakeCRM();$f->hideOwner=true;$f->opp['assignedTo']='B';[$r,$used]=runStage($f,$row);check($r['fully_synced']&&$used===6&&fields($f)===['assignedTo'],'direct owner mismatch corrected');
// Missing owner aliases on a validated direct GET mean unassigned, not unreadable.
$f=new FakeCRM();unset($f->opp['assignedTo']);[$r,$used,$m]=runStage($f,$row,20,'dry_run');
check($r['decision']==='dry_run_planned'&&$r['blocked']===[]&&$r['operations_simulated']===1&&array_column($r['results'],'action')===['opportunity_owner']&&$used===3&&!$f->puts,'omitted direct owner plans assignment only');
check($r['owner_integrity_before']===false&&$r['owner_pair_divergent']===true&&$m['owners_verifiable']===1&&$m['owner_source_mismatches']===1&&$m['owner_unverifiable']===0,'omitted direct owner is a verifiable mismatch');
[$r,$used,$m]=runStage($f,$row);
check($r['decision']==='changed'&&$r['fully_synced']&&$r['owner_integrity_after']===true&&$m['owner_integrity_restored']===1&&$used===6&&fields($f)===['assignedTo']&&strpos($f->puts[0][0],'/opportunities/')!==false&&$f->opp['assignedTo']==='A','assign missing owner and verify both objects');
$f->puts=[];$f->calls=[];[$r,$used]=runStage($f,$row);
check($r['decision']==='already_aligned'&&$r['fully_synced']&&$used===2&&!$f->puts,'assigned owner next pass is idempotent');
$f=new FakeCRM();$f->splitContract=true;unset($f->opp['assignedTo']);$f->opp['pipelineStageId']='s1';$f->contact['customFields']=[];
[$r,$used]=runStage($f,$row,20,'dry_run');
check($r['decision']==='dry_run_planned'&&$r['blocked']===[]&&$r['operations_simulated']===3&&array_column($r['results'],'action')===['opportunity_owner','stage','stage_field']&&$used===3&&!$f->puts,'split contract missing owner with stage and field changes');
[$r,$used]=runStage($f,$row);
check($r['decision']==='changed'&&$r['fully_synced']&&fields($f)===['assignedTo','pipelineStageId','customFields'],'split contract missing owner with multiple writes verified');
$f=new FakeCRM();unset($f->opp['assignedTo']);$f->fault=static function($f,$method,$url,$payload){if($method==='GET'&&strpos($url,'/opportunities/')!==false&&$f->puts){$o=$f->opp;unset($o['assignedTo'],$o['assignedUserId']);return reply(200,['opportunity'=>$o]);}return null;};
[$r,$used,$m]=runStage($f,$row);
check($r['decision']==='verification_required'&&$r['stop_reason']==='post_write_mismatch'&&!$r['fully_synced']&&$r['owner_integrity_after']===false&&$m['changes_applied']===0&&fields($f)===['assignedTo'],'acknowledged assignment with owner omitted on readback never succeeds');
$f=new FakeCRM();$f->opp['pipelineStageId']='s1';$f->fault=static function($f,$method,$url,$payload){if($method==='GET'&&strpos($url,'/opportunities/')!==false&&!$f->puts)unset($f->opp['assignedTo']);return null;};
[$r]=runStage($f,$row);check($r['fully_synced']&&fields($f)===['assignedTo','pipelineStageId'],'prewrite direct GET also recognizes missing owner');
foreach ([123,[], 'bad owner'] as $bad) {
    $f=new FakeCRM();$f->opp['assignedTo']=$bad;[$r]=runStage($f,$row);
    check($r['decision']==='pending'&&in_array('opportunity_owner_unverifiable',$r['blocked'],true)&&!$f->puts,'malformed direct owner stays blocked '.gettype($bad));
}
$f=new FakeCRM();$f->splitContract=true;unset($f->opp['assignedTo']);$f->opp['assignedUserId']='A';[$r,$used]=runStage($f,$row);
check($r['decision']==='already_aligned'&&$r['fully_synced']&&$used===3&&!$f->puts,'valid alternate owner alias remains authoritative');
$f=new FakeCRM();$f->splitContract=true;unset($f->opp['assignedTo']);$f->other=[['id'=>'o2','pipelineId'=>'other','status'=>'open']];$f->contact['assignedTo']='B';$f->contact['customFields']=[];[$r]=runStage($f,$row);
check(!$r['fully_synced']&&fields($f)===['assignedTo']&&strpos($f->puts[0][0],'/opportunities/')!==false&&in_array('shared_contact_review',$r['blocked'],true)&&in_array('shared_contact_owner',$r['blocked'],true)&&in_array('shared_contact_stage_field',$r['blocked'],true)&&$f->contact['assignedTo']==='B','missing target owner does not weaken shared-contact protections');
$f=new FakeCRM();$f->opp['assignedUserId']='B';[$r]=runStage($f,$row);check($r['decision']==='pending'&&!$f->puts,'conflicting owner aliases do not trigger blind writes');
$f=new FakeCRM();unset($f->contact['assignedTo']);[$r]=runStage($f,$row);check(!$r['fully_synced']&&!$f->puts&&in_array('contact_owner_unverifiable',$r['blocked'],true),'missing contact owner not assumed empty');
$f=new FakeCRM();$f->opp['status']='abandoned';[$r]=runStage($f,$row);check($r['fully_synced']&&fields($f)===['status']&&$f->opp['status']==='open','abandoned reopened');
$f=new FakeCRM();$f->contact['assignedTo']='B';$f->opp['assignedTo']='C';$f->opp['pipelineStageId']='s1';[$r,$used,$m]=runStage($f,array_replace($row,['responsable_id'=>999]));check(!$r['fully_synced']&&$f->contact['assignedTo']==='B'&&$f->opp['assignedTo']==='C'&&fields($f)===['pipelineStageId']&&$m['owner_mapping_missing']===1,'unmapped owner preserved, other field allowed');
$f=new FakeCRM();$f->contact['customFields']=[];[$r]=runStage($f,$row);check($r['fully_synced']&&fields($f)===['customFields']&&$f->contact['customFields'][0]['value']==='1|2|Seguimiento','missing field in valid list reconciled');
$f=new FakeCRM();unset($f->contact['customFields']);[$r]=runStage($f,$row);check($r['decision']==='pending'&&!$f->puts,'missing custom field envelope not treated as empty');
$f=new FakeCRM();$f->other=[['id'=>'o2','pipelineId'=>'other','status'=>'open','assignedTo'=>'B']];$f->contact['assignedTo']='B';$f->opp['assignedTo']='B';$f->contact['customFields']=[];[$r]=runStage($f,$row);check(!$r['fully_synced']&&$f->contact['assignedTo']==='B'&&$f->opp['assignedTo']==='A'&&fields($f)===['assignedTo']&&in_array('shared_contact_owner',$r['blocked'],true)&&in_array('shared_contact_stage_field',$r['blocked'],true),'shared contact protected, opportunity reconciled independently');
$f=new FakeCRM();$f->ambiguous=true;[$r]=runStage($f,$row);check($r['decision']==='ambiguous_contact'&&!$f->puts,'ambiguous identity blocks');
$f=new FakeCRM();[$r,$used]=runStage($f,$row,20,'productive',null,[$row,array_replace($row,['id'=>2])]);check($r['decision']==='identity_conflict'&&$used===0,'source conflict blocks');
$f=new FakeCRM();[$r,$used]=runStage($f,array_replace($row,['etapa_id'=>4]));check($r['decision']==='unmapped_stage'&&$used===0,'terminal source never reaches stage writes');
$f=new FakeCRM();$f->opp['status']='abandoned';$f->opp['pipelineStageId']='s1';$f->contact['assignedTo']='B';$f->opp['assignedTo']='B';$f->contact['customFields']=[];
$f->fault=static function($f,$method,$url,$payload){if($method==='PUT'&&isset($payload['pipelineStageId']))return reply(429,[],0,'30');return null;};
[$r,$used,$m]=runStage($f,$row);check($r['decision']==='partially_applied'&&$r['operations_planned']===5&&$r['writes_succeeded']===3&&$r['writes_failed']===1&&$r['operations_not_attempted']===1&&!$r['fully_synced']&&$r['retry_after']==='30','five change scenario stops at fourth PUT 429');
check($m['changes_applied']===0&&$m['writes_succeeded']===3&&$m['rate_limit_events']===1&&$m['owner_integrity_pending']===1,'partial is not counted as full success');
$f->fault=null;$f->puts=[];$f->calls=[];[$r]=runStage($f,$row);check($r['fully_synced']&&fields($f)===['pipelineStageId','customFields'],'retry recalculates only remaining writes');
$f=new FakeCRM();$f->contact['assignedTo']='B';$f->opp['assignedTo']='B';[$r]=runStage($f,$row,4);check($r['decision']==='partially_applied'&&$r['stop_reason']==='budget_exhausted'&&count($f->puts)===1,'budget exhaustion between owners');
$f->puts=[];[$r]=runStage($f,$row);check($r['fully_synced']&&count($f->puts)===1&&strpos($f->puts[0][0],'/opportunities/')!==false,'retry fixes only opportunity owner');
$f=new FakeCRM();$f->opp['assignedTo']='B';$f->fault=static function($f,$method,$url,$payload){if($method==='PUT'){$f->opp['assignedTo']='A';return reply(0,[],28);}return null;};[$r]=runStage($f,$row);check(!$r['fully_synced']&&$r['stop_reason']==='transport_error'&&count($f->puts)===1,'timeout not treated as successful');
$f->fault=null;$f->puts=[];[$r]=runStage($f,$row);check($r['decision']==='already_aligned'&&!$f->puts,'fresh retry observes timeout actually applied');
$f=new FakeCRM();$f->opp['assignedTo']='B';$f->fault=static function($f,$method,$url,$payload){if($method==='PUT'){$f->opp['assignedTo']='A';$f->contact['assignedTo']='B';return reply(200,['opportunity'=>$f->opp]);}return null;};[$r,$used,$m]=runStage($f,$row);check($r['decision']==='verification_required'&&$r['owner_integrity_after']===false&&$m['changes_applied']===0,'workflow side effect breaks pair despite acknowledged PUT');
$f=new FakeCRM();$f->opp['assignedTo']='B';[$r,$used]=runStage($f,$row,4);check($r['decision']==='verification_required'&&$r['stop_reason']==='budget_exhausted'&&!$r['fully_synced']&&$used===4,'verification budget exhausted, never claim full sync');
$f=new FakeCRM();$f->contact['assignedTo']='B';$f->opp['assignedTo']='B';[$r,$used,$m]=runStage($f,$row,3,'dry_run');check($r['decision']==='dry_run_planned'&&$r['operations_simulated']===2&&!$f->puts&&$used===3&&$m['writes_succeeded']===0,'dry run plans without PUT or write budget');
$f=new FakeCRM();$f->contact['assignedTo']='B';$f->opp['assignedTo']='B';$n=0;[$r]=runStage($f,$row,20,'productive',static function()use(&$n){return ++$n===1;});check($r['decision']==='partially_applied'&&$r['stop_reason']==='priority_yield'&&count($f->puts)===1,'coordinator hook stops before next PUT');
$f=new FakeCRM();$f->hideOwner=true;$f->fault=static function($f,$method,$url,$payload){if($method==='GET'&&strpos($url,'/opportunities/')!==false)return reply(200,['opportunity'=>array_replace($f->opp,['contactId'=>'other'])]);return null;};[$r]=runStage($f,$row);check($r['decision']==='invalid_response'&&!$f->puts,'direct read rejects mismatched contact');
$f=new FakeCRM();$f->opp['status']='unknown';[$r]=runStage($f,$row);check($r['decision']==='invalid_response'&&!$f->puts,'unknown status does not become open');
$f=new FakeCRM();$f->opp['assignedTo']='B';$f->fault=static function($f,$method,$url,$payload){if($method==='PUT')return reply(422,[]);return null;};[$r]=runStage($f,$row);check($r['decision']==='pending'&&$r['writes_failed']===1&&count($f->puts)===1,'definite rejection stops remaining changes');
$f=new FakeCRM();$f->contact['assignedTo']='B';$f->fault=static function($f,$method,$url,$payload){if($method==='GET'&&strpos($url,'/opportunities/')!==false){$f->opp['status']='won';return reply(200,['opportunity'=>$f->opp]);}return null;};[$r]=runStage($f,$row);check($r['decision']==='protected_status'&&!$f->puts,'prewrite authoritative status protects newly won opportunity');
$f=new FakeCRM();$f->other=[['id'=>'o2','pipelineId'=>'other','status'=>'abandoned','assignedTo'=>'B']];[$r]=runStage($f,$row);check($r['decision']==='pending'&&in_array('shared_contact_review',$r['blocked'],true)&&!$f->puts,'shared owner disagreement flagged even when current pair aligned');
$f=new FakeCRM();$f->opp['assignedTo']='B';[$r,$used]=runStage($f,$row,2);check($r['decision']==='budget_exhausted'&&!$f->puts&&$used===2,'budget before authoritative prewrite GET prevents mutation');
// Reproduce real API shapes in both initial planning and post-write verification.
$f=new FakeCRM();$f->splitContract=true;[$r,$used]=runStage($f,$row,17,'dry_run');
check($r['decision']==='already_aligned'&&$r['fully_synced']&&$used===3&&!$f->puts,'split contract aligned stage requires authoritative opportunity GET');
$f=new FakeCRM();$f->splitContract=true;$f->opp['assignedTo']='B';[$r,$used]=runStage($f,$row,17,'dry_run');
check($r['decision']==='dry_run_planned'&&$r['operations_simulated']===1&&$used===3&&!$f->puts,'split contract dry run simulates owner update only');
$f=new FakeCRM();$f->splitContract=true;$f->opp['assignedTo']='B';[$r,$used]=runStage($f,$row,17);
check($r['decision']==='changed'&&$r['fully_synced']&&$used===7&&fields($f)===['assignedTo'],'split contract post-write verifies fresh contact inventory and opportunity');
check(array_column($f->calls,0)===['POST','GET','GET','PUT','GET','POST','GET'],'split contract exact request sequence');
$f=new FakeCRM();$f->splitContract=true;$f->opp['assignedTo']='B';[$r,$used]=runStage($f,$row,6);
check($r['decision']==='verification_required'&&!$r['fully_synced']&&$r['stop_reason']==='budget_exhausted'&&$used===6&&count($f->puts)===1,'split contract verification budget remains bounded');
$f=new FakeCRM();$f->splitContract=true;$f->opp['assignedTo']='B';
$f->fault=static function($f,$method){if($method==='POST'&&$f->puts)return reply(200,['contacts'=>[['id'=>'c2','opportunities'=>[]]],'total'=>1]);return null;};
[$r]=runStage($f,$row);check($r['decision']==='verification_required'&&!$r['fully_synced']&&count($f->puts)===1,'split contract verification refuses changed contact identity');
$f=new FakeCRM();$f->splitContract=true;$f->other=[['id'=>'o2','pipelineId'=>'other','status'=>'open']];$f->contact['assignedTo']='B';$f->contact['customFields']=[];
[$r,$used]=runStage($f,$row);check($r['decision']==='pending'&&!$f->puts&&in_array('shared_contact_owner',$r['blocked'],true)&&in_array('shared_contact_stage_field',$r['blocked'],true)&&$used===3,'split contract preserves shared-contact safety');
$f=new FakeCRM();$f->splitContract=true;$f->other=[['id'=>'o2','pipelineId'=>'pipe','status'=>'open']];[$r,$used]=runStage($f,$row);
check($r['decision']==='ambiguous_opportunity'&&!$f->puts&&$used===2,'split contract ambiguous target blocks before opportunity GET');
$f=new FakeCRM();$f->splitContract=true;$f->opp['status']='abandoned';$f->opp['pipelineStageId']='s1';$f->opp['assignedTo']='B';$f->contact['assignedTo']='B';$f->contact['customFields']=[];
$many=array_replace($row,['emails'=>implode(';',array_map(static function($i){return 'mock'.$i.'@example.invalid';},range(1,8)))]);
[$r,$used]=runStage($f,$many,17);check($r['decision']==='verification_required'&&$r['stop_reason']==='budget_exhausted'&&$used===17&&count($f->puts)===5&&!$r['fully_synced'],'split contract worst case respects existing historical ceiling');
$f->puts=[];[$r,$used]=runStage($f,$many,17);check($r['decision']==='already_aligned'&&$used===10&&!$f->puts,'split contract next pass verifies without repeated writes');
echo 'ALL STAGE TESTS PASSED',PHP_EOL;
