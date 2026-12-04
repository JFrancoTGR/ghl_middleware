<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once dirname(__DIR__,2) . '/lib/sync_v3/ghl_client.php';
use SyncV3\{HttpClient, GhlClient, RequestBudget, ApiFailure};
function check(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException('FAIL ' . $label);
    echo 'PASS ' . $label . PHP_EOL;
}
function rejected(callable $fn,string $reason): void {
    try { $fn(); } catch (LogicException $e) { check($e->getMessage()===$reason,$reason); return; }
    throw new RuntimeException('FAIL expected ' . $reason);
}
function reply(int $status, $body, int $errno=0, ?string $retry=null): array {
    return ['status'=>$status,'body'=>is_array($body)?json_encode($body,JSON_THROW_ON_ERROR):$body,'errno'=>$errno,'retry_after'=>$retry];
}
// Only synthetic identifiers and injected transports. No .env or network.
$config=['project_id'=>1,'ghl_location_id'=>'loc-1','ghl_pipeline_id'=>'pipe-1',
    'ghl_stage_field_id'=>'cf-stage','stage_map'=>[1=>'stage-a',2=>'stage-b'],'owner_map'=>[63=>'owner-a']];
function client(array $config,RequestBudget $b,callable $fn,string $mode='productive'): GhlClient {
    return new GhlClient(new HttpClient($fn),$b,'mock-token','loc-1',$mode,$config);
}
$never=static function () { throw new RuntimeException('unexpected transport'); };
$b=new RequestBudget(0); $calls=0;
$ghl=new GhlClient(new HttpClient(static function () use (&$calls) { ++$calls; throw new RuntimeException('unexpected transport'); }),$b,'mock-token','loc-1','dry_run',$config);
check($ghl->mode()==='dry_run','explicit dry run mode');
foreach ([['status'=>'open'],['status'=>'won'],['status'=>'lost'],['status'=>'abandoned'],['assignedTo'=>'owner-a'],['pipelineStageId'=>'stage-b']] as $payload) {
    $r=$ghl->updateOpportunity('opp-1',$payload);
    check($r['decision']==='simulated' && !$r['attempted'],'simulate opportunity '.array_key_first($payload));
}
$cf=['customFields'=>[['id'=>'cf-stage','fieldValue'=>'1|2|Seguimiento']]];
check($ghl->updateContact('contact-1',$cf)['decision']==='simulated','simulate custom field');
check($ghl->updateContact('contact-1',['assignedTo'=>'owner-a'])['decision']==='simulated','simulate contact owner');
check($calls===0 && $b->used()===0,'dry run consumes no write budget or transport');
$readOnly=new GhlClient(new HttpClient($never),$b,'mock-token','loc-1');
check($readOnly->mode()==='dry_run','legacy constructor defaults to dry run');
rejected(static function() use($readOnly){$readOnly->updateOpportunity('opp-1',['status'=>'open']);},'write_config_required');
rejected(static function() use($never,$b){new GhlClient(new HttpClient($never),$b,'mock-token','loc-1','productive');},'write_config_required');
rejected(static function() use($never,$b,$config){client(array_replace($config,['ghl_location_id'=>'other']),$b,$never);},'invalid_write_config');
rejected(static function() use($never,$b,$config){client($config,$b,$never,'live');},'invalid_write_mode');
foreach ([['name'=>'blocked'],['pipelineId'=>'pipe-2'],['status'=>'invalid'],['assignedTo'=>null],['assignedTo'=>'unknown'],['pipelineStageId'=>'foreign-stage'],['status'=>'open','assignedTo'=>'owner-a']] as $payload) {
    rejected(static function() use($ghl,$payload){$ghl->updateOpportunity('opp-1',$payload);},count($payload)===1?'write_field_or_value_not_allowed':'invalid_write_payload');
}
foreach ([['email'=>'blocked@example.invalid'],['status'=>'won'],['customFields'=>[['id'=>'other','fieldValue'=>'1|2|Seguimiento']]],['customFields'=>[['id'=>'cf-stage','fieldValue'=>'2|2|Seguimiento']]],['customFields'=>[['id'=>'cf-stage','fieldValue'=>'1|999|Unknown']]],['customFields'=>[['id'=>'cf-stage','value'=>'1|2|Seguimiento']]]] as $payload) {
    rejected(static function() use($ghl,$payload){$ghl->updateContact('contact-1',$payload);},'write_field_or_value_not_allowed');
}
rejected(static function() use($ghl){$ghl->updateOpportunity('../opp-1',['status'=>'open']);},'invalid_write_payload');
check($calls===0 && $b->used()===0,'invalid payloads never reach transport');
// Shared read/write budget, exact method/path/header and strict acknowledgement.
$b=new RequestBudget(4);$calls=[];
$ghl=client($config,$b,static function($method,$url,$headers,$body) use(&$calls) {
    $payload=$body===null?null:json_decode($body,true,512,JSON_THROW_ON_ERROR);
    $calls[]=[$method,$url,$headers,$payload];
    if ($method==='GET') return reply(200,['opportunity'=>['id'=>'opp-1','pipelineId'=>'pipe-1','assignedTo'=>'owner-old','status'=>'open']]);
    if (strpos($url,'/opportunities/')!==false) return reply(200,['opportunity'=>['id'=>'opp-1','pipelineId'=>'pipe-1']+$payload]);
    if (isset($payload['customFields'])) return reply(200,['contact'=>['id'=>'contact-1','locationId'=>'loc-1','customFields'=>[['id'=>'cf-stage','value'=>$payload['customFields'][0]['fieldValue']]]]]);
    return reply(200,['contact'=>['id'=>'contact-1','locationId'=>'loc-1']+$payload]);
});
check($ghl->getOpportunity('opp-1')['assignedTo']==='owner-old','authoritative opportunity GET');
check($ghl->updateOpportunity('opp-1',['pipelineStageId'=>'stage-b'])['decision']==='acknowledged','stage write acknowledged');
check($ghl->updateContact('contact-1',['assignedTo'=>'owner-a'])['decision']==='acknowledged','contact owner acknowledged');
check($ghl->updateContact('contact-1',$cf)['decision']==='acknowledged','custom field acknowledged');
check($calls[0][0]==='GET' && $calls[0][1]==='https://services.leadconnectorhq.com/opportunities/opp-1' && $calls[1][0]==='PUT' && $calls[1][1]===$calls[0][1] && $calls[1][3]===['pipelineStageId'=>'stage-b'] && in_array('Version: 2021-07-28',$calls[1][2],true),'exact opportunity contract');
check($calls[2][1]==='https://services.leadconnectorhq.com/contacts/contact-1' && $calls[3][3]===$cf,'exact contact contract');
$r=$ghl->updateOpportunity('opp-1',['status'=>'won']);
check($r['reason']==='budget_exhausted' && !$r['attempted'] && count($calls)===4 && $b->used()===4,'shared budget blocks PUT before transport');
$b=new RequestBudget(5);$calls=0;
$ghl=client($config,$b,static function($method,$url,$headers,$body) use(&$calls){++$calls;return reply(200,['opportunity'=>['id'=>'opp-1','pipelineId'=>'pipe-1']+json_decode($body,true,512,JSON_THROW_ON_ERROR)]);});
foreach (['open','won','lost','abandoned'] as $status) {
    check($ghl->updateOpportunity('opp-1',['status'=>$status])['decision']==='acknowledged','acknowledged status '.$status);
}
check($ghl->updateOpportunity('opp-1',['assignedTo'=>'owner-a'])['decision']==='acknowledged' && $calls===5 && $b->used()===5,'opportunity owner acknowledged');
$b=new RequestBudget(1);$calls=0;
$ghl=client($config,$b,static function($method) use(&$calls){++$calls;return reply(200,['opportunity'=>['id'=>'opp-1','pipelineId'=>'pipe-1','status'=>'open']]);},'dry_run');
$ghl->getOpportunity('opp-1');
check($ghl->updateOpportunity('opp-1',['status'=>'won'])['decision']==='simulated' && $calls===1 && $b->used()===1,'dry run reads may consume budget but never sends PUT');
// Every uncertain result must stop further PUTs, even when spare budget exists.
$cases=[
    ['timeout',reply(0,'',28),'transport_error'],
    ['server error',reply(503,'{}'),'http_error'],
    ['request timeout HTTP',reply(408,'{}'),'http_error'],
    ['malformed JSON',reply(200,'bad JSON'),'invalid_json'],
    ['empty response',reply(204,''),'invalid_json'],
    ['wrong id',reply(200,['opportunity'=>['id'=>'other','pipelineId'=>'pipe-1','status'=>'won']]),'write_response_unconfirmed'],
    ['wrong pipeline',reply(200,['opportunity'=>['id'=>'opp-1','pipelineId'=>'pipe-2','status'=>'won']]),'write_response_unconfirmed'],
    ['wrong location',reply(200,['opportunity'=>['id'=>'opp-1','pipelineId'=>'pipe-1','locationId'=>'other','status'=>'won']]),'write_response_unconfirmed'],
    ['mismatched status',reply(200,['opportunity'=>['id'=>'opp-1','pipelineId'=>'pipe-1','status'=>'open']]),'write_response_unconfirmed'],
    ['missing status',reply(200,['opportunity'=>['id'=>'opp-1','pipelineId'=>'pipe-1']]),'write_response_unconfirmed'],
    ['explicit error',reply(200,['success'=>false,'opportunity'=>['id'=>'opp-1','pipelineId'=>'pipe-1','status'=>'won']]),'write_response_unconfirmed'],
];
foreach ($cases as [$label,$response,$reason]) {
    $b=new RequestBudget(3);$calls=0;
    $ghl=client($config,$b,static function() use(&$calls,$response){++$calls;return $response;});
    $r=$ghl->updateOpportunity('opp-1',['status'=>'won']);
    check($r['decision']==='verification_required' && $r['reason']===$reason && $r['attempted'],$label.' requires verification');
    $r=$ghl->updateContact('contact-1',['assignedTo'=>'owner-a']);
    check($r['reason']==='write_verification_required' && !$r['attempted'] && $calls===1 && $b->used()===1,$label.' blocks blind retry and subsequent write');
}
$b=new RequestBudget(3);$calls=0;
$ghl=client($config,$b,static function($method) use(&$calls){++$calls;return $method==='PUT'?reply(429,'{}',0,'45'):reply(200,['opportunity'=>['id'=>'opp-1','pipelineId'=>'pipe-1']]);});
$r=$ghl->updateOpportunity('opp-1',['assignedTo'=>'owner-a']);
check($r['decision']==='rate_limited' && $r['http']===429 && $r['retry_after']==='45','write 429 and Retry-After');
check($ghl->updateContact('contact-1',$cf)['reason']==='cooldown_required','429 blocks next PUT');
try {$ghl->getOpportunity('opp-1'); throw new RuntimeException('FAIL expected cooldown');}
catch(ApiFailure $e){check($e->reason==='cooldown_required' && $calls===1 && $b->used()===1,'429 blocks subsequent read as well');}
$b=new RequestBudget(2);
$ghl=client($config,$b,static function(){return reply(422,['message'=>'private payload']);});
$r=$ghl->updateOpportunity('opp-1',['status'=>'lost']);
check($r['decision']==='rejected' && $r['http']===422 && $r['attempted'] && strpos(json_encode($r),'private')===false,'definite rejection with no raw body');
$b=new RequestBudget(2);$calls=0;
$ghl=client($config,$b,static function($method) use(&$calls){++$calls;return $method==='PUT'?reply(0,'',28):reply(200,['opportunity'=>['id'=>'opp-1','pipelineId'=>'pipe-1','status'=>'won']]);});
check($ghl->updateOpportunity('opp-1',['status'=>'won'])['decision']==='verification_required','timeout may have applied remote change');
check($ghl->getOpportunity('opp-1')['status']==='won' && $calls===2,'read allowed to verify uncertain result');
check($ghl->updateOpportunity('opp-1',['status'=>'won'])['reason']==='write_verification_required' && $calls===2,'read does not silently clear write latch');
$b=new RequestBudget(2);
$ghl=client($config,$b,static function(){return reply(200,['contact'=>['id'=>'contact-1','customFields'=>[['id'=>'cf-stage','value'=>'1|1|Asignado']]]]);});
check($ghl->updateContact('contact-1',$cf)['decision']==='verification_required','ignored custom field not acknowledged');
$b=new RequestBudget(1);
$ghl=client($config,$b,static function(){return reply(200,['opportunity'=>['id'=>'opp-1','pipelineId'=>'pipe-2']]);});
try {$ghl->getOpportunity('opp-1'); throw new RuntimeException('FAIL expected pipeline error');}
catch(ApiFailure $e){check($e->reason==='unexpected_pipeline','authoritative read rejects wrong pipeline');}
echo 'ALL WRITE TESTS PASSED',PHP_EOL;
