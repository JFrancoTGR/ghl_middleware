<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/sync_v3/membership.php';
require_once __DIR__.'/../lib/sync_v3/diagnostics.php';
use SyncV3\MembershipIdentity;
use SyncV3\MembershipIndex;
use SyncV3\MembershipPolicy;
use SyncV3\IdentityIndex;
use SyncV3\DiagnosticContext;
use SyncV3\ApiFailure;

$checks=0;
function check(bool $ok,string $label):void { global $checks; ++$checks; if(!$ok) throw new RuntimeException($label); }
function rejects(callable $fn,string $label):void { try{$fn();}catch(InvalidArgumentException|DomainException $e){check(true,$label);return;} check(false,$label); }
function row(int $id,?string $email,?string $phone):array {return ['id'=>$id,'proyecto_id'=>5,'emails'=>$email,'telefonos'=>$phone];}
function contact(string $id,?string $email,?string $phone,array $extraE=[],array $extraP=[]):array {return ['id'=>$id,'locationId'=>'LOC','email'=>$email,'phone'=>$phone,'additionalEmails'=>$extraE,'additionalPhones'=>$extraP];}
function snapshot(MembershipIdentity $identity,int $ts,array $contacts,string $gen='a'):MembershipIndex {$i=new MembershipIndex($identity,str_repeat($gen,32),$ts);$i->addPage($contacts,count($contacts),$ts);$i->addPage([],count($contacts),$ts+1);return $i;}
try {
    $t=100000;
    $id=new MembershipIdentity('LOC',str_repeat('x',32));
    $a=row(1,'CASE@example.invalid','+52 55 1234 5678');
    $b=row(2,'missing@example.invalid','+525512345679');
    $c=row(3,'other@example.invalid',null);
    $d=row(4,null,'+525512345670');
    $e=row(5,'conflict@example.invalid','+525512345671');
    $f=row(6,null,null);
    $src=new IdentityIndex(5,[$a,$b,$c,$d,$e,$f]);
    $contacts=[contact('A','case@example.invalid','+5215512345678'),contact('B','b@example.invalid',null,['other@example.invalid'],[['phone'=>'+525512345670']]),contact('C','conflict@example.invalid',null),contact('D',null,'+525512345671')];
    $idx=snapshot($id,$t,$contacts);
    check($idx->complete(),'complete snapshot');
    $ea=$idx->classify(5,$a,$src,$t+1,300);
    check($ea['status']==='membership_candidate'&&$ea['contact_id']==='A','normalized dual match');
    $eb=$idx->classify(5,$b,$src,$t+1,300);
    check($eb['status']==='membership_not_found','complete negative');
    check($idx->classify(5,$c,$src,$t+1,300)['contact_id']==='B','additional email');
    check($idx->classify(5,$d,$src,$t+1,300)['contact_id']==='B','additional phone');
    check($idx->classify(5,$e,$src,$t+1,300)['status']==='membership_conflict','cross contact conflict');
    check($idx->classify(5,$f,$src,$t+1,300)['reason']==='no_identifiers','missing identifiers');
    $dup=new IdentityIndex(5,[$a,row(99,'case@example.invalid',null)]);
    check($idx->classify(5,$a,$dup,$t+1,300)['reason']==='source_identity_conflict','source conflict precedes admission');
    check($idx->classify(5,$a,$src,$t+300,300)['reason']==='inventory_expired','expiry boundary');
    check($idx->classify(5,$b,$src,$t,300)['reason']==='inventory_expired','future finish');
    $partial=new MembershipIndex($id,str_repeat('b',32),$t);$partial->addPage([$contacts[0]],4,$t);
    check($partial->classify(5,$b,$src,$t+1,300)['status']==='membership_unknown','partial cannot deny');
    $partial->abort();check(!$partial->complete(),'aborted not complete');
    rejects(fn()=>$partial->addPage([],4,$t+1),'aborted cannot seal');
    $bad=new MembershipIndex($id,str_repeat('c',32),$t);$bad->addPage([$contacts[0]],2,$t);
    rejects(fn()=>$bad->addPage([$contacts[0]],2,$t+1),'duplicate page');check(!$bad->complete(),'duplicate invalidates');
    $bad=new MembershipIndex($id,str_repeat('c',32),$t);$bad->addPage([$contacts[0]],2,$t);
    rejects(fn()=>$bad->addPage([],1,$t+1),'changed total');
    $bad=new MembershipIndex($id,str_repeat('c',32),$t);$bad->addPage([$contacts[0]],2,$t);
    rejects(fn()=>$bad->addPage([],2,$t+1),'short inventory');
    $bad=new MembershipIndex($id,str_repeat('c',32),$t);rejects(fn()=>$bad->addPage([],0,$t),'empty inventory conservative');
    $bad=new MembershipIndex($id,str_repeat('c',32),$t);$other=$contacts[0];$other['locationId']='OTHER';rejects(fn()=>$bad->addPage([$other],1,$t),'cross location');
    $bad=new MembershipIndex($id,str_repeat('c',32),$t);$other=$contacts[0];unset($other['additionalPhones']);rejects(fn()=>$bad->addPage([$other],1,$t),'missing extra field');
    $bad=new MembershipIndex($id,str_repeat('c',32),$t);$other=$contacts[0];$other['additionalEmails']=[42];rejects(fn()=>$bad->addPage([$other],1,$t),'malformed extra value');
    check($id->source(5,$a)['fingerprint']===$id->source(5,row(1,'case@example.invalid','5512345678'))['fingerprint'],'equivalent canonical identity');
    check($id->source(5,$a)['fingerprint']!==$id->source(5,row(1,'changed@example.invalid','5512345678'))['fingerprint'],'identity changes');
    check($id->source(5,$a)['fingerprint']!==(new MembershipIdentity('OTHER',str_repeat('x',32)))->source(5,$a)['fingerprint'],'location isolation');
    check($id->source(5,$a)['fingerprint']!==(new MembershipIdentity('LOC',str_repeat('y',32)))->source(5,$a)['fingerprint'],'key rotation');
    $encoded=json_encode($id->source(5,$a),JSON_THROW_ON_ERROR);check(!str_contains($encoded,'example.invalid')&&!str_contains($encoded,'5512345678'),'no plaintext tokens');
    $plan=MembershipPolicy::plan($eb,null,$t+1);check($plan['would_defer']&&$plan['action']==='reconcile_normally'&&$plan['misses']===1&&$plan['next_review_at']===$t+3600,'shadow first miss');
    $prior=$eb+$plan;
    check(MembershipPolicy::plan($eb,$prior,$t+10)['next_review_at']===$t+3600,'same snapshot cannot extend');
    check(!MembershipPolicy::plan($eb,$prior,$t+300)['would_defer'],'stale evidence no defer');
    check(!MembershipPolicy::plan($eb,null,$t+1,'off')['would_defer'],'disabled');
    check(!MembershipPolicy::plan($ea,$prior,$t+1)['would_defer'],'candidate normal resolver');
    check(!MembershipPolicy::plan(['status'=>'membership_unknown'],$prior,$t+1)['would_defer'],'unknown normal resolver');
    $early=snapshot($id,$t+100,$contacts,'b')->classify(5,$b,$src,$t+101,300);
    $earlyPlan=MembershipPolicy::plan($early,$prior,$t+101);check($earlyPlan['misses']===1&&$earlyPlan['next_review_at']===$t+3600,'early refresh cannot escalate');
    $next=snapshot($id,$t+3600,$contacts,'c')->classify(5,$b,$src,$t+3601,300);
    $nextPlan=MembershipPolicy::plan($next,$prior,$t+3601);check($nextPlan['misses']===2&&$nextPlan['next_review_at']===$t+3600+21600,'second due miss');
    $third=snapshot($id,$nextPlan['next_review_at'],$contacts,'d')->classify(5,$b,$src,$nextPlan['next_review_at']+1,300);
    $thirdPlan=MembershipPolicy::plan($third,$next+$nextPlan,$nextPlan['next_review_at']+1);check($thirdPlan['misses']===3&&$thirdPlan['next_review_at']===$nextPlan['next_review_at']+86400,'third due miss');
    $fourth=snapshot($id,$thirdPlan['next_review_at'],$contacts,'e')->classify(5,$b,$src,$thirdPlan['next_review_at']+1,300);
    check(MembershipPolicy::plan($fourth,$third+$thirdPlan,$thirdPlan['next_review_at']+1)['misses']===3,'cap');
    $changed=row(2,'new@example.invalid','+525512345679');$changedSrc=new IdentityIndex(5,[$changed]);
    $changedEvidence=$idx->classify(5,$changed,$changedSrc,$t+1,300);
    check(MembershipPolicy::plan($changedEvidence,$prior,$t+1)['misses']===1,'changed identity starts fresh');
    $arrived=snapshot($id,$t+100,array_merge($contacts,[contact('E','missing@example.invalid',null)]),'f');
    check(!MembershipPolicy::plan($arrived->classify(5,$b,$src,$t+101,300),$prior,$t+101)['would_defer'],'new contact reenters');
    rejects(fn()=>MembershipPolicy::plan($eb,$prior,$t+1,'active'),'active mode impossible in B1');
    $diagnostic=DiagnosticContext::fromException('logger','priority_yield',new InvalidArgumentException('invalid_yield_priority'));
    check($diagnostic['diagnostic_code']==='invalid_yield_priority','known cause');
    $diagnostic=DiagnosticContext::fromException('coordination','open_grant',new RuntimeException('coordination_error',0,new LogicException('adaptive_grant_already_owned')));
    check($diagnostic['outer_code']==='coordination_error'&&$diagnostic['diagnostic_code']==='adaptive_grant_already_owned','safe inner cause');
    $diagnostic=DiagnosticContext::fromException('lookup','get_contact',new ApiFailure('http_error',403));check($diagnostic['http']===403&&$diagnostic['diagnostic_code']==='http_error','http preserved');
    $diagnostic=DiagnosticContext::fromException('lookup','get_contact',new RuntimeException('TOKEN=secret person@example.invalid'));
    check($diagnostic['diagnostic_code']==='unclassified_exception'&&!str_contains(json_encode($diagnostic),'secret'),'raw error sanitized');
    check(DiagnosticContext::yieldContext(3,3,true)['diagnostic_code']==='yield_context_valid','adaptive peer yield');
    check(DiagnosticContext::yieldContext(3,3,false)['diagnostic_code']==='invalid_yield_priority','legacy peer rejected');
    check(DiagnosticContext::yieldContext(3,5,true)['diagnostic_code']==='invalid_yield_priority','out of range');
    check(DiagnosticContext::yieldContext(3,null,true)['diagnostic_code']==='yield_context_valid','adaptive target unknown');
    rejects(fn()=>DiagnosticContext::fromException('secret','x',new RuntimeException()),'closed diagnostic vocabulary');
    echo "========== RC3.2 B1 QA ==========\nAssertions: $checks\nExternal API requests: 0\nProduction writes: 0\nRESULT: PASS\n";
} catch(Throwable $e) { fwrite(STDERR,"RESULT: FAIL | ".$e->getMessage()."\n");exit(1); }
