<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once dirname(__DIR__,2).'/lib/sync_v3/identity_resolver.php';
use SyncV3\{HttpClient, GhlClient, RequestBudget, IdentityIndex, IdentityResolver};
function check(bool $ok,string $name): void { if (!$ok) throw new RuntimeException('FAIL '.$name); echo 'PASS '.$name.PHP_EOL; }
function row(int $id,string $email='a@example.invalid',string $phone='(52) 5512345678',array $extra=[]): array {
    return array_replace(['id'=>$id,'proyecto_id'=>1,'clave'=>(string)$id,'prospecto_id'=>$id,'emails'=>$email,'telefonos'=>$phone],$extra);
}
function runCase(array $row,array $all,array $responses,int $limit=10): array {
    $calls=[]; $budget=new RequestBudget($limit);
    $transport=static function($method,$url,$headers,$body) use (&$calls,&$responses) {
        $calls[]=[$method,$url,$body];
        if (!$responses) throw new RuntimeException('unexpected_transport');
        $r=array_shift($responses);
        return ['status'=>$r[0],'body'=>$r[1],'errno'=>$r[2]??0,'retry_after'=>$r[3]??null];
    };
    $ghl=new GhlClient(new HttpClient($transport),$budget,'mock','loc');
    $res=(new IdentityResolver($ghl,new IdentityIndex(1,$all),'pipeline','loc'))->resolve($row);
    return [$res,$calls,$budget->used()];
}
$a=row(1); $b=row(2,'b@example.invalid','+525599998888');
check(SyncV3\identityKey(1,6502)==='1:6502' && SyncV3\identityKey(1,6503)==='1:6503','stable id not clave');
check(SyncV3\identityEmails(' A@EXAMPLE.INVALID; a@example.invalid, invalid ')===['a@example.invalid'],'email normalization');
check(SyncV3\identityPhones('(52) 5512345678, +5215512345678, 5512345678, 55 1234 5678 ext 3')===['+525512345678'],'phone normalization and legacy 521');
$unique=[200,'{"contacts":[{"id":"c1","locationId":"loc"}],"total":1}'];
$none=[200,'{"contacts":[],"total":0}'];
$contact=[200,'{"contact":{"id":"c1","locationId":"loc","opportunities":[{"id":"o1","pipelineId":"pipeline"},{"id":"o2","pipelineId":"other"}]}}'];
[$r,$calls,$used]=runCase($a,[$a,$b],[$unique,$contact]);
check($r['decision']==='resolved' && $r['opportunity']['id']==='o1' && $r['matched_by']==='email' && $used===2,'unique email and pipeline');
check(json_decode($calls[0][2],true)['filters'][0]['value']==='a@example.invalid' && $calls[1][0]==='GET','search then authoritative contact GET');
[$r,$calls]=runCase($a,[$a,$b],[$none,$unique,$contact]);
check($r['decision']==='resolved' && $r['matched_by']==='phone' && json_decode($calls[1][2],true)['filters'][0]['value']==='+525512345678','phone fallback only after empty email');
[$r]=runCase($a,[$a,$b],[$none,$none]); check($r['decision']==='contact_not_found','valid missing contact');
foreach ([[200,'{"contacts":[{"id":"c1"},{"id":"c2"}]}'],[200,'{"contacts":[{"id":"c1"}],"total":2}'],[200,'{"contacts":[{"id":"c1"}],"meta":{"nextPage":2}}']] as $response) {
    [$r,$calls]=runCase($a,[$a],[$response]); check($r['decision']==='ambiguous_contact' && count($calls)===1,'ambiguous or paginated search');
}
$c=row(3,'a@example.invalid; other@example.invalid','');
[$r]=runCase($c,[$c],[$unique,[200,'{"contacts":[{"id":"c2"}]}']]);check($r['decision']==='ambiguous_contact','different email candidates disagree');
[$r]=runCase($c,[$c],[$unique,$unique,$contact]);check($r['decision']==='resolved','multiple emails same contact');
[$r]=runCase($a,[$a],[$unique,[200,'{"contact":{"id":"c1","opportunities":[{"id":"o1","pipelineId":"pipeline"},{"id":"o2","pipelineId":"pipeline"}]}}']]);check($r['decision']==='ambiguous_opportunity','multiple target opportunities');
[$r]=runCase($a,[$a],[$unique,[200,'{"contact":{"id":"c1","opportunities":[]}}']]);check($r['decision']==='opportunity_not_found','valid empty opportunity list');
foreach (['{"contact":{"id":"c1"}}','{"contact":{"id":"c1","opportunities":{}}}','{"contact":{"id":"c1","opportunities":[{"pipelineId":"pipeline"}]}}','{"contact":{"id":"c1","opportunities":[{"id":"o1","pipelineId":"pipeline","contactId":"c2"}]}}'] as $bad) {
    [$r]=runCase($a,[$a],[$unique,[200,$bad]]);check($r['decision']==='invalid_response','invalid opportunity payload not empty');
}
foreach ([[500,'{}'],[0,'',28],[404,'{}']] as $bad) {
    [$r,$calls]=runCase($a,[$a],[$bad]);check($r['decision']==='lookup_error' && count($calls)===1,'HTTP or transport failure does not fallback');
}
[$r,$calls]=runCase($a,[$a],[[200,'{"contacts":{}}']]);check($r['decision']==='invalid_response' && count($calls)===1,'malformed contact lookup');
[$r,$calls]=runCase($a,[$a],[[429,'{}',0,'30']]);check($r['decision']==='rate_limited' && $r['retry_after']==='30' && count($calls)===1,'429 preserved');
[$r,$calls]=runCase($a,[$a],[$unique],1);check($r['decision']==='budget_exhausted' && count($calls)===1,'budget pause during resolution');
foreach ([row(2,'b@example.invalid','+525599998888',['clave'=>'1','created_at'=>'2025-01-01 00:00:00']),row(2,'b@example.invalid','+525599998888',['prospecto_id'=>1]),row(2,'a@example.invalid','+525599998888'),row(2,'b@example.invalid','+5215512345678'),$a,row(0,'a@example.invalid','')] as $peer) {
    [$r,$calls]=runCase($a,[$a,$peer],[]);check($r['decision']==='identity_conflict' && !$calls,'source collision blocks before GHL');
}
$d=row(9,'bad','bad');[$r,$calls]=runCase($d,[$d],[]);check($r['decision']==='no_identifiers' && !$calls,'missing usable identifiers');
$d=row(9,implode(',',array_map(static function($i){return 'mock'.$i.'@example.invalid';},range(1,9))),'');[$r,$calls]=runCase($d,[$d],[]);check($r['decision']==='identity_review_required' && !$calls,'bounded candidate fanout');
// QA-7B observed contract: search has opportunities, direct contact GET does not.
$observedSearch=[200,'{"contacts":[{"id":"c1","locationId":"loc","assignedTo":"old","opportunities":[{"pipelineId":"pipeline","id":"o1","monetaryValue":0,"pipelineStageId":"s1","status":"open"}]}],"total":1,"traceId":"mock-trace"}'];
$observedGet=[200,'{"contact":{"id":"c1","locationId":"loc","assignedTo":"fresh","customFields":[{"id":"cf","value":"1|1|Asignado"}]}}'];
[$r,$calls,$used]=runCase($a,[$a],[$observedSearch,$observedGet]);
check($r['decision']==='resolved'&&$r['opportunity']['id']==='o1'&&$r['contact']['assignedTo']==='fresh'&&$used===2,'real split search and contact GET contract');
check($r['contact']['customFields'][0]['value']==='1|1|Asignado'&&!array_key_exists('assignedTo',$r['opportunity']),'missing embedded opportunity owner remains unknown');
[$r,$calls]=runCase($a,[$a],[$none,$observedSearch,$observedGet]);
check($r['decision']==='resolved'&&$r['matched_by']==='phone'&&count($calls)===3,'split contract phone fallback');
foreach (['{}','null','{"0":{"id":"o1","pipelineId":"pipeline"}}','[{"pipelineId":"pipeline"}]','[{"id":"o1","pipelineId":"pipeline","contactId":"c2"}]'] as $malformed) {
    [$r,$calls]=runCase($a,[$a],[[200,'{"contacts":[{"id":"c1","opportunities":'.$malformed.'}],"total":1}'],$observedGet]);
    check($r['decision']==='invalid_response'&&count($calls)===1,'malformed search inventory fails closed');
}
[$r]=runCase($a,[$a],[[200,'{"contacts":[{"id":"c1","opportunities":[]}],"total":1}'],$observedGet]);
check($r['decision']==='opportunity_not_found','explicit empty search inventory is valid');
[$r]=runCase($a,[$a],[[200,'{"contacts":[{"id":"c1","opportunities":[{"id":"o1","pipelineId":"pipeline"},{"id":"o2","pipelineId":"pipeline"}]}]}'],$observedGet]);
check($r['decision']==='ambiguous_opportunity','multiple target opportunities in search block');
[$r]=runCase($a,[$a],[[200,'{"contacts":[{"id":"c1","opportunities":[{"id":"o2","pipelineId":"other"}]}]}'],$observedGet]);
check($r['decision']==='opportunity_not_found','foreign pipeline in search is not selected');
[$r]=runCase($a,[$a],[$observedSearch,[200,'{"contact":{"id":"c1","opportunities":{}}}']]);
check($r['decision']==='invalid_response','valid search does not mask malformed direct inventory');
[$r]=runCase($a,[$a],[$observedSearch,$contact]);
check($r['decision']==='invalid_response'&&$r['reason']==='unexpected_opportunity_inventory','different direct and search inventory blocks');
[$r]=runCase($c,[$c],[$observedSearch,[200,'{"contacts":[{"id":"c1","opportunities":[{"id":"o2","pipelineId":"pipeline"}]}]}'],$observedGet]);
check($r['decision']==='invalid_response'&&$r['reason']==='unexpected_opportunity_inventory','different search candidates inventory blocks');
[$r]=runCase($c,[$c],[$observedSearch,$unique,$observedGet]);
check($r['decision']==='resolved'&&$r['opportunity']['id']==='o1','missing later search inventory does not discard available inventory');
if (isset($argv[1])) {
    $j=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);
    $rows=$j['data']; $index=new IdentityIndex(1,$rows); $counts=['all'=>count($rows),'within_period'=>0,'identity_conflict_within_period'=>0,'signals'=>[]];
    foreach ($rows as $row) {
        if ((int)$row['proyecto_id']!==1 || substr($row['created_at'],0,10)<'2026-01-01') continue;
        ++$counts['within_period'];$c=$index->conflicts($row);
        if ($c['reasons']) ++$counts['identity_conflict_within_period'];
        foreach($c['reasons'] as $reason) $counts['signals'][$reason]=($counts['signals'][$reason]??0)+1;
    }
    echo 'FIXTURE AGGREGATES '.json_encode($counts,JSON_THROW_ON_ERROR).PHP_EOL;
}
echo 'ALL IDENTITY TESTS PASSED'.PHP_EOL;
