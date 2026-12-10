<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(403);exit;}
use SyncV3\{BoundedServicePolicy,AdaptiveArbitration,AdaptivePriorityPolicy,DynamicIntent,ServiceMemory};
$repo=$argv[1]??dirname(__DIR__,4);require_once $repo.'/new/lib/sync_v3/bounded_service_policy.php';
const LOC='qa-d4a-location';const NOW=2000000000;const IDS=[1,2,5,12,13,19];
$passed=0;$exit=0;$owners=[];$roots=[];
function check(bool $ok,string $label):void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);++$passed;echo 'PASS '.$label.PHP_EOL;}
function rejects(callable $fn,string $label):void {try{$fn();}catch(InvalidArgumentException|OverflowException $e){check(true,$label);return;}throw new RuntimeException('FAIL '.$label);}
function root():string {global $roots;$p=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sync-v3-d4a-'.bin2hex(random_bytes(8));if(!mkdir($p,0700))throw new RuntimeException('fixture_root');$roots[]=$p;return $p;}
function cleanup(string $p):void {foreach(new FilesystemIterator($p,FilesystemIterator::SKIP_DOTS) as $f){if($f->isDir()&&!$f->isLink())cleanup($f->getPathname());else unlink($f->getPathname());}rmdir($p);}
function publish(string $root,int $id,int $p,int $wait,string $mode='productive'):array {
    global $owners;$lane=ServiceMemory::LANES[$p-1];$s=ServiceMemory::initial(LOC,$id,$lane,$mode);
    for($at=NOW-$wait;$at<NOW;$at+=300)$s=ServiceMemory::observe($s,LOC,$id,$lane,$mode,$at,true);
    $s=ServiceMemory::observe($s,LOC,$id,$lane,$mode,NOW,true);
    $d=(new AdaptivePriorityPolicy())->evaluate(LOC,$id,$lane,$mode,NOW,true,$s);
    $o=new DynamicIntent($root,LOC,$id,$lane);if(!$o->tryPublish($d,NOW))throw new RuntimeException('fixture_publish');$owners[]=$o;
    return ['project_id'=>$id,'lane'=>$lane,'report'=>$o->inspect($mode,NOW)];
}
function rank(array $s,array $active,string $mode='productive',int $now=NOW):array {
    $units=[];foreach(IDS as $id)foreach(ServiceMemory::LANES as $i=>$lane)$units[$id.':'.$lane]=['project_id'=>$id,'lane'=>$lane,'report'=>['status'=>'inactive','nominal_active'=>false,'nominal_priority'=>$i+1,'metadata'=>null]];
    foreach($active as $u)$units[$u['project_id'].':'.$u['lane']]=$u;
    return (new AdaptiveArbitration())->rank(LOC,$mode,$now,$s['tie_round'],array_values($units));
}
function issue(BoundedServicePolicy $p,array $s,array $active,array $u,string $mode='productive'):array {
    $r=$p->open($s,rank($s,$active,$mode),NOW,$u['project_id'],$u['lane']);if($r['decision']!=='opened')throw new RuntimeException('fixture_open_'.$r['decision']);return $r['state'];
}
function reserve(BoundedServicePolicy $p,array $s,array $active,string $mode='productive'):array {
    return $p->reserve($s,$s['grant']['grant_id'],rank($s,$active,$mode),NOW);
}
function finish(BoundedServicePolicy $p,array $s,?array $result=null):array {return $p->finish($s,$s['grant']['grant_id'],$result);}
try {
    $p=new BoundedServicePolicy(LOC,IDS);$initial=$p->initial();$p->validate($initial);
    $r=root();$h=publish($r,2,3,2700);$h2=publish($r,5,4,3000);$d=publish($r,1,2,0);$d1=publish($r,19,1,0);$ordinary=publish($r,12,4,0);
    $active=[$h,$h2,$d,$ordinary];$s=$initial;
    check($p->select($s,rank($s,[]),NOW)===['reason'=>'no_candidates','candidate'=>null],'empty complete scope');
    check($p->select($s,rank($s,array_merge($active,[$d1])),NOW)['candidate']['nominal_priority']===1,'P1 reserved');
    check($p->select($s,rank($s,$active),NOW)['candidate']['project_id']===2,'D3 order before limits');
    $x=$p->open($s,rank($s,$active),NOW,1,'terminal_daily');check($x['decision']==='not_selected'&&$x['state']===$s,'nonwinner cannot open');
    $s=issue($p,$s,$active,$h);$g=$s['grant']['grant_id'];
    check($s['promoted_grants']===1&&$s['promoted_requests']===0&&$s['tie_round']===1,'charge opening not HTTP');
    check($p->select($s,rank($s,$active),NOW)['reason']==='grant_open','single grant only');
    rejects(fn()=>$p->reserve($s,$g+1,rank($s,$active),NOW),'wrong generation');
    $x=reserve($p,$s,array_merge($active,[$d1]));check($x['decision']==='higher_priority'&&$x['state']===$s,'new P1 preempts at reservation');
    $x=reserve($p,$s,[$d,$ordinary]);check($x['decision']==='intent_unverified'&&$x['state']===$s,'own inactive loses grant eligibility');
    $x=$p->reserve($s,$g,rank($s,$active,'productive',NOW+180),NOW+180);check($x['decision']==='intent_unverified','expired metadata cannot reserve');
    for($i=1;$i<=5;++$i){$x=reserve($p,$s,$active);$s=$x['state'];check($x['decision']==='reserved'&&$s['promoted_requests']===$i&&$s['grant']['requests_reserved']===$i,'reservation '.$i);}
    $x=reserve($p,$s,$active);check($x['decision']==='promotion_grant_exhausted'&&$x['state']===$s,'strict cap no sixth reservation');
    $f=finish($p,$s);$s=$f['state'];check(!$f['effective_service']&&$f['requests_reserved']===5&&$s['grant']===null&&$s['promoted_requests']===5,'finish no refund/no credit');
    rejects(fn()=>$p->finish($s,$g),'closed generation cannot finish twice');
    $s=issue($p,$s,$active,$h);check($s['promoted_grants']===2,'second promotion grant counted');
    for($i=6;$i<=10;++$i){$x=reserve($p,$s,$active);$s=$x['state'];check($x['decision']==='reserved'&&$s['promoted_requests']===$i,'second grant reservation '.$i);}
    $s=finish($p,$s)['state'];$sel=$p->select($s,rank($s,$active),NOW);
    check($sel['reason']==='terminal_daily_protected'&&$sel['candidate']['project_id']===1,'P2 opportunity after bounded promotions');
    check($p->select($s,rank($s,array_merge($active,[$d1])),NOW)['candidate']['nominal_priority']===1,'P1 still wins after cap');
    $s=issue($p,$s,$active,$d);check($s['promoted_grants']===2&&$s['promoted_requests']===10,'P2 admission does not reset allowance');
    $s=finish($p,$s)['state'];check($p->select($s,rank($s,$active),NOW)['reason']==='terminal_daily_protected','empty P2 grant cannot reset');
    $s=issue($p,$s,$active,$d);$s=reserve($p,$s,$active)['state'];check($s['promoted_grants']===0&&$s['promoted_requests']===0,'first native P2 reservation restores allowance');
    $aligned=['decision'=>'already_aligned','fully_synced'=>true,'operations_planned'=>0,'operations_not_attempted'=>0,'writes_succeeded'=>0,'writes_failed'=>0,'operations_simulated'=>0,'results'=>[],'stop_reason'=>null,'http'=>null];
    $f=finish($p,$s,$aligned);$s=$f['state'];check($f['effective_service']&&$f['requests_reserved']===1,'C2 verified alignment credit');
    check($p->select($s,rank($s,$active),NOW)['candidate']['project_id']===2,'promotions restored');
    // No HTTP grant can hide a failed result. Abandonment never refunds.
    $s=issue($p,$s,$active,$h);$s=reserve($p,$s,$active)['state'];$f=finish($p,$s,array_replace($aligned,['decision'=>'identity_conflict','fully_synced'=>false]));$s=$f['state'];check(!$f['effective_service']&&$s['promoted_requests']===1,'conflict consumes allowance but not service credit');
    $s=issue($p,$s,$active,$h);$g=$s['grant']['grant_id'];$f=$p->abandon($s,$g);$s=$f['state'];check(!$f['effective_service']&&$s['promoted_grants']===2&&$s['promoted_requests']===1,'abandoned empty grant counted');
    check($p->select($s,rank($s,$active),NOW)['reason']==='terminal_daily_protected','grant cap independent of request cap');
    // With no native P2, saturated counters must not block useful work.
    for($i=0;$i<4;++$i){$only=[$h,$h2,$ordinary];$s=issue($p,$s,$only,$h);for($j=0;$j<5;++$j)$s=reserve($p,$s,$only)['state'];$s=finish($p,$s)['state'];check($s['promoted_grants']===2&&$s['promoted_requests']===min(10,1+5*($i+1)),'work-conserving saturated allowance '.$i);}
    $s=issue($p,$s,[$h],$h);$x=reserve($p,$s,$active);check($x['decision']==='terminal_daily_protected'&&$x['state']===$s,'P2 arrival blocks further promoted reservations');$s=finish($p,$s)['state'];
    $unknown=$d;$unknown['report']=['status'=>'guard_busy','nominal_active'=>null,'nominal_priority'=>2,'metadata'=>null];
    $ranks=rank($s,[$h,$unknown]);check($p->select($s,$ranks,NOW)['candidate']['nominal_fallback'],'uncertain native P2 conservatively protected');
    $x=$p->open($s,$ranks,NOW,1,'terminal_daily');check($x['decision']==='unverified_requester'&&$x['state']===$s,'unknown contender not authorized');
    // Same shared counters across modes, but no cross-mode grant reuse.
    $dry=publish(root(),5,2,0,'dry_run');$s=issue($p,$s,[$dry],$dry,'dry_run');
    rejects(fn()=>$p->reserve($s,$s['grant']['grant_id'],rank($s,[$dry]),NOW),'cross-mode reservation refused');
    $s=reserve($p,$s,[$dry],'dry_run')['state'];check($s['promoted_grants']===0&&$s['promoted_requests']===0,'dry-run native P2 uses same resource allowance');
    $f=finish($p,$s,$aligned);$s=$f['state'];check($f['effective_service'],'dry-run verified service credit only in grant mode');
    $s=issue($p,$s,[$ordinary],$ordinary);for($i=0;$i<7;++$i)$s=reserve($p,$s,[$ordinary])['state'];check($s['grant']['requests_reserved']===7&&$s['promoted_grants']===0&&$s['promoted_requests']===0,'nominal grant not subject to promotion cap');$s=finish($p,$s)['state'];
    // Independent request cap can be stricter than grant cap.
    $small=new BoundedServicePolicy(LOC,IDS,9,3,2);$t=$small->initial();$t=issue($small,$t,$active,$h);for($i=0;$i<2;++$i)$t=reserve($small,$t,$active)['state'];$t=finish($small,$t)['state'];
    $t=issue($small,$t,$active,$h);$t=reserve($small,$t,$active)['state'];$x=reserve($small,$t,$active);check($x['decision']==='terminal_daily_protected'&&$t['promoted_grants']===2&&$t['promoted_requests']===3,'request cap independent of grant cap');
    $t=finish($small,$t)['state'];check($small->select($t,rank($t,$active),NOW)['reason']==='terminal_daily_protected','request cap blocks new promotion');
    // Complete inventory and explicit timestamp/round are mandatory.
    $rank=rank($initial,$active);foreach(['as_of_epoch'=>NOW-1,'tie_round'=>1,'mode'=>'bad','scope_count'=>23,'candidate_count'=>0,'excluded_count'=>0,'rotation_start_project'=>99,'nominal_fallback_count'=>1] as $key=>$v){$bad=$rank;$bad[$key]=$v;rejects(fn()=>$p->select($initial,$bad,NOW),'invalid rank '.$key);}
    $bad=$rank;$bad['candidates'][0]['effective_priority']=1;rejects(fn()=>$p->select($initial,$bad,NOW),'forged P1 promotion');
    $bad=$rank;$bad['excluded'][0]=$bad['excluded'][1];rejects(fn()=>$p->select($initial,$bad,NOW),'duplicate scope');
    $bad=$rank;array_pop($bad['excluded']);rejects(fn()=>$p->select($initial,$bad,NOW),'missing scope');
    foreach(['schema'=>2,'location_hash'=>'bad','projects'=>[1,2],'limits'=>[],'revision'=>-1,'tie_round'=>1,'promoted_grants'=>3,'promoted_requests'=>11,'grant'=>[]] as $key=>$v){$bad=$initial;$bad[$key]=$v;rejects(fn()=>$p->validate($bad),'invalid state '.$key);}
    rejects(fn()=>(new BoundedServicePolicy('other',IDS))->validate($initial),'location isolated');
    rejects(fn()=>$small->validate($initial),'policy mismatch cannot reset state');
    rejects(fn()=>new BoundedServicePolicy(LOC,[1,1]),'duplicate project config');
    rejects(fn()=>new BoundedServicePolicy(LOC,IDS,0),'invalid grant limit');
    rejects(fn()=>new BoundedServicePolicy(LOC,IDS,2,3,4),'invalid per-grant limit');
    $s=$initial;$s['revision']=PHP_INT_MAX;rejects(fn()=>$p->open($s,rank($s,$active),NOW,2,'stage_historical'),'revision overflow fails closed');
    // Promotion changes and service-credit boundaries, with D1/D2 fixtures.
    $low=publish(root(),2,3,0);$s=issue($p,$initial,[$h],$h);
    $x=reserve($p,$s,[$low]);check($x['decision']==='priority_changed'&&$x['state']===$s,'changed effective priority requires new grant');
    $f=finish($p,$s,$aligned);check($f['effective_service']&&$f['state']['grant']===null&&$f['requests_reserved']===0,'verified service independent of HTTP reservations');
    $oneStep=publish(root(),2,4,1200);$s=issue($p,$initial,[$oneStep],$oneStep);check($s['grant']['effective_priority']===3&&$s['promoted_grants']===1,'P4 to P3 also bounded');
    $s=reserve($p,$s,[$oneStep])['state'];$x=reserve($p,$s,[$oneStep,$d]);check($x['decision']==='higher_priority','native P2 outranks effective P3');
    $s=finish($p,$s)['state'];check($s['promoted_requests']===1,'preemption preserves prior reservations');
    // All six projects compete; two promoted grants per P2 opportunity.
    $all=[];$r=root();foreach(IDS as $id){$all[]=publish($r,$id,2,0);$all[]=publish($r,$id,3,2700);$all[]=publish($r,$id,4,3000);}
    $s=$initial;$sequence=[];
    for($i=0;$i<12;++$i){$sel=$p->select($s,rank($s,$all),NOW);$winner=$sel['candidate'];$sequence[]=$winner['nominal_priority'];
        $s=issue($p,$s,$all,$winner);$limit=$winner['promotion_level']>0?5:1;
        for($j=0;$j<$limit;++$j){$x=reserve($p,$s,$all);if($x['decision']!=='reserved')throw new RuntimeException('simulation_reservation_'.$x['decision']);$s=$x['state'];}
        $s=finish($p,$s)['state'];
        check($winner['nominal_priority']===($i%3===2?2:3),'six-project contested grant '.$i);
    }
    check($sequence===[3,3,2,3,3,2,3,3,2,3,3,2],'bounded contested schedule');
    check($s['promoted_requests']===0&&$s['promoted_grants']===0,'last native P2 reservation restores limits');
    // Full six-project equal P1 rotations; tie-round increments on every grant.
    $tie=[];$r=root();foreach(IDS as $id)$tie[]=publish($r,$id,1,300);$s=$initial;
    for($i=0;$i<12;++$i){$sel=$p->select($s,rank($s,$tie),NOW);$id=IDS[$i%6];check($sel['candidate']['project_id']===$id,'rotation round '.$i);$s=issue($p,$s,$tie,$tie[$i%6]);$s=finish($p,$s)['state'];}
    check($s['tie_round']===12&&$s['revision']===24&&$s['grant']===null,'rotation state across empty grants');
    check($initial===$p->initial(),'pure state transitions leave original state unchanged');
} catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);$exit=1;}
finally {foreach($owners as $o)$o->close();foreach($roots as $r)cleanup($r);}
echo "\n========== D4A BOUNDED SERVICE POLICY QA SUMMARY ==========\nAssertions passed: $passed\nRESULT: ".($exit===0?'PASS':'FAIL').PHP_EOL;exit($exit);
