<?php
declare(strict_types=1);

use SyncV3\ServiceEvidence;
use SyncV3\ServiceMemory;

$repo=$argv[1]??dirname(__DIR__,4);
require_once $repo.'/new/lib/sync_v3/service_evidence.php';
require_once $repo.'/new/lib/sync_v3/service_memory.php';

$assertions=0;
function check(bool $ok,string $name):void
{
    global $assertions;
    if (!$ok) throw new RuntimeException('FAIL '.$name);
    ++$assertions; echo 'PASS '.$name.PHP_EOL;
}
function record(string $decision,array $overrides=[]):array
{
    return array_replace(['decision'=>$decision,'fully_synced'=>false,'operations_planned'=>0,
        'operations_not_attempted'=>0,'writes_succeeded'=>0,'writes_failed'=>0,'operations_simulated'=>0,
        'results'=>[],'stop_reason'=>null,'http'=>null,'retry_after'=>null],$overrides);
}
function expected(string $mode,string $kind,?bool $runnable=null,bool $effective=false):array
{ return ['mode'=>$mode,'kind'=>$kind,'runnable'=>$runnable,'effective_service'=>$effective]; }
function assess(string $name,array $r,string $mode,string $kind,bool $effective=false):void
{
    $e=ServiceEvidence::fromRecord($r,$mode);
    check($e===expected($mode,$kind,null,$effective),$name.' classification');
    check(ServiceEvidence::shouldPersist($e)===$effective,$name.' persistence gate');
}
function throwsMode(callable $f):bool
{
    try { $f(); } catch (InvalidArgumentException $e) { return $e->getMessage()==='invalid_service_evidence_mode'; }
    return false;
}
$ack=['action'=>'terminal_status','decision'=>'acknowledged','reason'=>'write_acknowledged','attempted'=>true,'http'=>200,'retry_after'=>null];
$sim=['action'=>'terminal_status','decision'=>'simulated','reason'=>'dry_run','attempted'=>false,'http'=>0,'retry_after'=>null];
$uncertain=['action'=>'stage','decision'=>'verification_required','reason'=>'write_response_unconfirmed','attempted'=>true,'http'=>200,'retry_after'=>null];
$deferred=['action'=>'stage','decision'=>'deferred','reason'=>'write_verification_required','attempted'=>false,'http'=>0,'retry_after'=>null];
$aligned=record('already_aligned',['fully_synced'=>true]);
$stageAligned=$aligned+['owner_checked'=>true,'owner_integrity_after'=>true,'blocked'=>[]];
$changed=record('changed',['fully_synced'=>true,'operations_planned'=>1,'writes_succeeded'=>1,'results'=>[$ack]]);
$stageChanged=record('changed',['fully_synced'=>true,'operations_planned'=>2,'writes_succeeded'=>2,
    'results'=>[array_replace($ack,['action'=>'stage']),array_replace($ack,['action'=>'contact_owner','http'=>204])],
    'owner_integrity_after'=>true,'blocked'=>[]]);
$planned=record('dry_run_planned',['operations_planned'=>1,'operations_simulated'=>1,'results'=>[$sim]]);
try {
    foreach (['productive','dry_run'] as $mode) {
        foreach ([['unknown',null],['idle',false],['runnable',true]] as [$label,$ready]) {
            $e=ServiceEvidence::fromProbe($ready,$mode);
            check($e===expected($mode,'demand_'.$label,$ready),$mode.' '.$label.' probe');
            check(ServiceEvidence::shouldPersist($e)===($ready!==null),$mode.' '.$label.' persistence gate');
        }
        assess($mode.' terminal aligned',$aligned,$mode,'verified_aligned',true);
        assess($mode.' stage aligned',$stageAligned,$mode,'verified_aligned',true);
        assess($mode.' protected stage',record('protected_status',['blocked'=>[]]),$mode,'protected');
        foreach (['identity_conflict','ambiguous_contact','ambiguous_opportunity','identity_review_required','no_identifiers',
            'unmapped_stage','invalid_response','contact_not_found','opportunity_not_found'] as $decision) {
            assess($mode.' '.$decision,record($decision),$mode,'review_required');
        }
        foreach (['priority_yield','lock_busy','shared_budget_exhausted','budget_exhausted','cooldown_required','deadline',
            'coordination_error','day_changed','rate_limit','rate_limited','snapshot_yield','batch_limit'] as $reason) {
            assess($mode.' stop '.$reason,record('pending',['stop_reason'=>$reason]),$mode,'resource_deferred');
        }
        assess($mode.' resolver yield',record('pending',['reason'=>'priority_yield','http'=>0]),$mode,'resource_deferred');
        assess($mode.' rate 429',record('lookup_error',['http'=>429]),$mode,'resource_deferred');
        foreach ([401,403] as $http) assess($mode.' access '.$http,record('lookup_error',['http'=>$http]),$mode,'access_error');
        assess($mode.' lookup failure',record('lookup_error',['http'=>503]),$mode,'retry_required');
        assess($mode.' ordinary pending',record('pending'),$mode,'retry_required');
        assess($mode.' blocked owner',record('pending',['blocked'=>['unmapped_owner']]),$mode,'review_required');
        assess($mode.' unknown outcome',record('future_engine_decision'),$mode,'unclassified');
    }
    assess('terminal verified mutation',$changed,'productive','verified_changed',true);
    assess('stage verified mutation',$stageChanged,'productive','verified_changed',true);
    assess('dry run planned',$planned,'dry_run','simulated');
    assess('dry run blocked plan',array_replace($planned,['decision'=>'pending','blocked'=>['shared_contact_review']]),'dry_run','review_required');
    assess('verified-looking mutation dry run',$changed,'dry_run','invalid_evidence');
    assess('simulation in productive',$planned,'productive','invalid_evidence');
    assess('partial with successful PUT',record('partially_applied',['operations_planned'=>2,'operations_not_attempted'=>1,'writes_succeeded'=>1,
        'results'=>[$ack],'stop_reason'=>'priority_yield']),'productive','verification_pending');
    assess('post-write mismatch',array_replace($changed,['decision'=>'verification_required','fully_synced'=>false,'stop_reason'=>'post_write_mismatch']),'productive','verification_pending');
    assess('verification interrupted by 429',array_replace($changed,['decision'=>'verification_required','fully_synced'=>false,'stop_reason'=>'rate_limit','http'=>429]),'productive','verification_pending');
    assess('uncertain PUT',record('pending',['operations_planned'=>1,'writes_failed'=>1,'results'=>[$uncertain],'stop_reason'=>'write_response_unconfirmed']),'productive','verification_pending');
    assess('blocked uncertain PUT',record('pending',['operations_planned'=>1,'operations_not_attempted'=>1,'results'=>[$deferred],'stop_reason'=>'write_verification_required']),'productive','verification_pending');
    assess('gate before write',record('pending',['operations_planned'=>1,'operations_not_attempted'=>1,'stop_reason'=>'priority_yield']),'productive','resource_deferred');
    assess('pending acknowledged mutation',array_replace($changed,['decision'=>'pending','fully_synced'=>false]),'productive','verification_pending');
    $bad=[
        'missing decision'=>array_diff_key($aligned,['decision'=>1]),
        'missing fully_synced'=>array_diff_key($aligned,['fully_synced'=>1]),
        'truthy string'=>array_replace($aligned,['fully_synced'=>'true']),
        'unverified alignment'=>array_replace($aligned,['fully_synced'=>false]),
        'unverified change'=>array_replace($changed,['fully_synced'=>false]),
        'pending claims sync'=>array_replace($aligned,['decision'=>'pending']),
        'missing counters'=>array_diff_key($aligned,['writes_failed'=>1]),
        'negative counters'=>array_replace($aligned,['writes_failed'=>-1]),
        'string counters'=>array_replace($aligned,['writes_failed'=>'0']),
        'missing stop'=>array_diff_key($aligned,['stop_reason'=>1]),
        'missing HTTP'=>array_diff_key($aligned,['http'=>1]),
        'invalid HTTP'=>array_replace($aligned,['http'=>'200']),
        'out of range HTTP'=>array_replace($aligned,['http'=>600]),
        'error HTTP'=>array_replace($aligned,['http'=>503]),
        'stop on alignment'=>array_replace($aligned,['stop_reason'=>'priority_yield']),
        'reason on alignment'=>array_replace($aligned,['reason'=>'pending']),
        'invalid reason'=>array_replace($aligned,['reason'=>['bad']]),
        'blocked alignment'=>array_replace($aligned,['blocked'=>['unmapped_owner']]),
        'invalid blocked field'=>array_replace($aligned,['blocked'=>null]),
        'invalid results field'=>array_replace($aligned,['results'=>null]),
        'aligned with operations'=>array_replace($changed,['decision'=>'already_aligned']),
        'changed without operations'=>array_replace($aligned,['decision'=>'changed']),
        'left exceeds plan'=>array_replace($aligned,['operations_not_attempted'=>1]),
        'counter overflow'=>array_replace($changed,['writes_succeeded'=>PHP_INT_MAX,'writes_failed'=>PHP_INT_MAX]),
        'unattempted operation'=>array_replace($changed,['operations_planned'=>2,'operations_not_attempted'=>1]),
        'failed operation'=>array_replace($changed,['operations_planned'=>2,'writes_failed'=>1]),
        'missing acknowledgements'=>array_replace($changed,['results'=>[]]),
        'invalid acknowledgement'=>array_replace($changed,['results'=>[array_replace($ack,['decision'=>'verification_required'])]]),
        'unattempted acknowledgement'=>array_replace($changed,['results'=>[array_replace($ack,['attempted'=>false])]]),
        'failed acknowledgement HTTP'=>array_replace($changed,['results'=>[array_replace($ack,['http'=>500])]]),
        'unexpected acknowledgement reason'=>array_replace($changed,['results'=>[array_replace($ack,['reason'=>'unexpected_write_failure'])]]),
        'null acknowledgement'=>array_replace($changed,['results'=>[null]]),
        'protected with write'=>array_replace($changed,['decision'=>'protected_status','fully_synced'=>false]),
    ];
    foreach ($bad as $name=>$r) assess($name,$r,'productive','invalid_evidence');
    assess('dry run no simulated operations',record('dry_run_planned'),'dry_run','invalid_evidence');
    assess('dry run simulated but attempted',array_replace($planned,['results'=>[array_replace($sim,['attempted'=>true])]]),'dry_run','invalid_evidence');
    check(throwsMode(fn()=>ServiceEvidence::fromProbe(true,'other')),'reject probe mode');
    check(throwsMode(fn()=>ServiceEvidence::fromRecord($aligned,'other')),'reject record mode');
    check(ServiceEvidence::fromRecord($aligned+['contact'=>['email'=>'private@example.invalid'],'opportunity'=>['id'=>'private']], 'productive')===expected('productive','verified_aligned',null,true),'no source payload in evidence');

    // Exercise the exact C1 model contract without touching live state or files.
    $loc='qa-location-c2';$project=2;$lane='stage_historical';$mode='productive';$t=1796832000;
    $s=ServiceMemory::initial($loc,$project,$lane,$mode);
    $apply=static function(array $s,array $e,int $at)use($loc,$project,$lane,$mode):array {
        if ($e['mode']!==$mode) throw new LogicException('scope_mismatch');
        return ServiceEvidence::shouldPersist($e)?ServiceMemory::observe($s,$loc,$project,$lane,$mode,$at,$e['runnable'],$e['effective_service']):$s;
    };
    check($apply($s,ServiceEvidence::fromProbe(null,$mode),$t)===$s,'unknown probe leaves initial state');
    $s=$apply($s,ServiceEvidence::fromProbe(true,$mode),$t);
    check($s['demand_state']==='runnable'&&$s['last_effective_service_at']===null,'demand alone is not service');
    check($apply($s,ServiceEvidence::fromRecord(record('identity_conflict'),$mode),$t+1)===$s,'review leaves prior demand and service untouched');
    $s=$apply($s,ServiceEvidence::fromRecord($aligned,$mode),$t+2);
    check($s['last_effective_service_at']===$t+2&&$s['demand_observed_at']===$t,'service does not refresh demand timestamp');
    check($apply($s,ServiceEvidence::fromRecord(record('pending',['stop_reason'=>'priority_yield']),$mode),$t+3)===$s,'yield does not reset service age');
    $s=$apply($s,ServiceEvidence::fromProbe(false,$mode),$t+4);
    check($s['demand_state']==='idle'&&$s['last_effective_service_at']===$t+2,'idle preserves last effective service');
    $s=$apply($s,ServiceEvidence::fromRecord($changed,$mode),$t+5);
    check($s['demand_state']==='idle'&&$s['demand_observed_at']===$t+4&&$s['last_effective_service_at']===$t+5,'verified service does not invent remaining demand');
    check($s['revision']===4,'only real observations advance revision');
    $dry=ServiceMemory::initial($loc,$project,$lane,'dry_run');
    $e=ServiceEvidence::fromRecord($aligned,'dry_run');
    $dry=ServiceMemory::observe($dry,$loc,$project,$lane,$e['mode'],$t+6,$e['runnable'],$e['effective_service']);
    check($dry['mode']==='dry_run'&&$dry['last_effective_service_at']===$t+6&&$s['last_effective_service_at']===$t+5,'dry run verification remains separately scoped');
    echo PHP_EOL.'========== C2 SERVICE EVIDENCE QA SUMMARY =========='.PHP_EOL;
    echo 'Assertions passed: '.$assertions.PHP_EOL.'RESULT: PASS'.PHP_EOL;
} catch (Throwable $e) { fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1); }
